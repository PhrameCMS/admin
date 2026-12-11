<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Form\FormModule;
use PhrameCms\Theme\ThemeModule;

final class BootstrapSmokeTest extends TestCase
{
    public function testAutoloaderRegistersAdminNamespacesAndDependencies(): void
    {
        $autoloader = require dirname(__DIR__) . '/vendor/autoload.php';
        self::assertInstanceOf(ClassLoader::class, $autoloader);

        $psr4 = $autoloader->getPrefixesPsr4();
        self::assertArrayHasKey('PhrameCms\\Admin\\', $psr4);
        self::assertArrayHasKey('PhrameCms\\Admin\\Tests\\', $psr4);

        self::assertNotFalse($autoloader->findFile(ModuleInterface::class));
        self::assertNotFalse($autoloader->findFile(ThemeModule::class));
        self::assertNotFalse($autoloader->findFile(FormModule::class));
    }
}
