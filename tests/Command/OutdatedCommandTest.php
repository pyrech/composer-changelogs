<?php

/*
 * This file is part of the composer-changelogs project.
 *
 * (c) Loïck Piera <pyrech@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Pyrech\ComposerChangelogs\tests\Command;

use Composer\Composer;
use Composer\Config;
use Composer\EventDispatcher\EventDispatcher;
use Composer\Factory;
use Composer\IO\BufferIO;
use Composer\Package\Link;
use Composer\Package\Package;
use Composer\Package\RootPackage;
use Composer\Repository\ArrayRepository;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\RepositoryManager;
use Composer\Semver\Constraint\MatchAllConstraint;
use PHPUnit\Framework\TestCase;
use Pyrech\ComposerChangelogs\Command\OutdatedCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class OutdatedCommandTest extends TestCase
{
    private BufferIO $io;
    private Composer $composer;
    private RootPackage $rootPackage;

    protected function setUp(): void
    {
        $this->io = new BufferIO();

        $config = new Config(false, realpath(__DIR__ . '/../fixtures/local'));
        $config->merge([
            'config' => [
                'home' => __DIR__,
            ],
        ]);

        $this->rootPackage = new RootPackage('my/project', '1.0.0.0', '1.0.0');

        $repositoryManager = new RepositoryManager($this->io, $config, Factory::createHttpDownloader($this->io, $config));
        $repositoryManager->setLocalRepository(new InstalledArrayRepository([
            $this->createPackage('foo/bar', '1.0.0.0', 'v1.0.0'),
            $this->createPackage('foo/baz', '2.0.0.0', 'v2.0.0'),
        ]));
        $repositoryManager->addRepository(new ArrayRepository([
            $this->createPackage('foo/bar', '1.0.0.0', 'v1.0.0'),
            $this->createPackage('foo/bar', '1.1.0.0', 'v1.1.0'),
            $this->createPackage('foo/bar', '2.0.0.0-RC1', 'v2.0.0-RC1'),
            $this->createPackage('foo/baz', '2.0.0.0', 'v2.0.0'),
        ]));

        $this->composer = new Composer();
        $this->composer->setConfig($config);
        $this->composer->setPackage($this->rootPackage);
        $this->composer->setRepositoryManager($repositoryManager);
        $this->composer->setEventDispatcher(new EventDispatcher($this->composer, $this->io));
    }

    public function testItDisplaysTheChangelogsOfOutdatedPackages()
    {
        $this->execute([]);

        $expectedOutput = <<<OUTPUT
Outdated packages:

 - foo/bar can be updated from v1.0.0 to v1.1.0 minor
   See changes: https://github.com/foo/bar/compare/v1.0.0...v1.1.0
   Release notes: https://github.com/foo/bar/releases/tag/v1.1.0


OUTPUT;

        $this->assertSame($expectedOutput, $this->io->getOutput());
    }

    public function testItFollowsTheRootMinimumStability()
    {
        $this->rootPackage->setMinimumStability('RC');

        $this->execute([]);

        $this->assertStringContainsString('foo/bar can be updated from v1.0.0 to v2.0.0-RC1 major', $this->io->getOutput());
    }

    public function testItOnlyShowsDirectDependenciesWithTheDirectOption()
    {
        $this->rootPackage->setRequires([
            'foo/baz' => new Link('my/project', 'foo/baz', new MatchAllConstraint(), Link::TYPE_REQUIRE, '*'),
        ]);

        $this->execute(['--direct' => true]);

        $this->assertSame("All packages are up to date.\n", $this->io->getOutput());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(array $input): void
    {
        $command = new OutdatedCommand();
        $command->setComposer($this->composer);
        $command->setIO($this->io);

        $command->run(new ArrayInput($input), new NullOutput());
    }

    private function createPackage(string $name, string $version, string $prettyVersion): Package
    {
        $package = new Package($name, $version, $prettyVersion);
        $package->setSourceUrl(sprintf('https://github.com/%s.git', $name));

        return $package;
    }
}
