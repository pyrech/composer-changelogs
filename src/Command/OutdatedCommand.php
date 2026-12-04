<?php

/*
 * This file is part of the composer-changelogs project.
 *
 * (c) Loïck Piera <pyrech@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Pyrech\ComposerChangelogs\Command;

use Composer\Command\BaseCommand;
use Composer\Composer;
use Composer\DependencyResolver\Operation\UpdateOperation;
use Composer\Package\BasePackage;
use Composer\Package\PackageInterface;
use Composer\Package\RootPackageInterface;
use Composer\Package\Version\VersionSelector;
use Composer\Repository\PlatformRepository;
use Composer\Repository\RepositorySet;
use Composer\Semver\Comparator;
use Pyrech\ComposerChangelogs\ChangelogsPlugin;
use Pyrech\ComposerChangelogs\Config\ConfigBuilder;
use Pyrech\ComposerChangelogs\Config\ConfigLocator;
use Pyrech\ComposerChangelogs\Factory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Displays the changelogs summary of the packages that could be updated,
 * the same way it is displayed after a "composer update", but without
 * updating anything.
 */
final class OutdatedCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->setName('changelogs:outdated')
            ->setDescription('Shows the changelogs of the packages that could be updated, without updating them')
            ->addOption('direct', 'D', InputOption::VALUE_NONE, 'Shows only packages that are directly required by the root package')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $composer = $this->requireComposer();
        $rootPackage = $composer->getPackage();

        $configLocator = new ConfigLocator($composer);
        $config = (new ConfigBuilder())->build(
            $configLocator->getConfig(ChangelogsPlugin::EXTRA_KEY),
            $configLocator->getPath(ChangelogsPlugin::EXTRA_KEY)
        );
        $outputter = Factory::createOutdatedOutputter($config->getGitlabHosts());

        $versionSelector = $this->createVersionSelector($composer);

        foreach ($this->getInstalledPackages($composer, (bool) $input->getOption('direct')) as $installedPackage) {
            $latestPackage = $this->findLatestPackage($installedPackage, $rootPackage, $versionSelector);

            if ($latestPackage && $this->isOutdated($installedPackage, $latestPackage)) {
                $outputter->addOperation(new UpdateOperation($installedPackage, $latestPackage));
            }
        }

        if ($outputter->isEmpty()) {
            $this->getIO()->write('<info>All packages are up to date.</info>');

            return 0;
        }

        $this->getIO()->write($outputter->getOutput());

        return 0;
    }

    private function createVersionSelector(Composer $composer): VersionSelector
    {
        $rootPackage = $composer->getPackage();

        $repositorySet = new RepositorySet($rootPackage->getMinimumStability(), $rootPackage->getStabilityFlags());
        foreach ($composer->getRepositoryManager()->getRepositories() as $repository) {
            $repositorySet->addRepository($repository);
        }

        $platformOverrides = $composer->getConfig()->get('platform') ?: [];

        return new VersionSelector($repositorySet, new PlatformRepository([], $platformOverrides));
    }

    /**
     * @return PackageInterface[]
     */
    private function getInstalledPackages(Composer $composer, bool $directOnly): array
    {
        $packages = $composer->getRepositoryManager()->getLocalRepository()->getCanonicalPackages();

        if (!$directOnly) {
            return $packages;
        }

        $rootPackage = $composer->getPackage();
        $directNames = array_keys(array_merge($rootPackage->getRequires(), $rootPackage->getDevRequires()));

        return array_filter(
            $packages,
            static fn (PackageInterface $package): bool => in_array($package->getName(), $directNames, true)
        );
    }

    /**
     * Mimics how "composer outdated" picks the latest version: the newest
     * one allowed by the root minimum stability, ignoring the root constraints.
     */
    private function findLatestPackage(PackageInterface $package, RootPackageInterface $rootPackage, VersionSelector $versionSelector): ?PackageInterface
    {
        $name = $package->getName();
        $stabilityFlags = $rootPackage->getStabilityFlags();

        $stability = $rootPackage->getMinimumStability();
        if (isset($stabilityFlags[$name])) {
            $stability = (string) array_search($stabilityFlags[$name], BasePackage::STABILITIES, true);
        }
        if ($rootPackage->getPreferStable()) {
            $stability = $package->getStability();
        }

        // A dev-x branch is always considered to be on its latest version, only look for new commits on it
        $targetVersion = str_starts_with($package->getVersion(), 'dev-') ? $package->getVersion() : null;

        return $versionSelector->findBestCandidate($name, $targetVersion, $stability) ?: null;
    }

    private function isOutdated(PackageInterface $installedPackage, PackageInterface $latestPackage): bool
    {
        if ($installedPackage->isDev()) {
            return $installedPackage->getSourceReference() !== $latestPackage->getSourceReference();
        }

        return Comparator::greaterThan($latestPackage->getVersion(), $installedPackage->getVersion());
    }
}
