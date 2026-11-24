<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Contract;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Exception\AdminTemplateException;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\SchemaFormMapper;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Core\Exception\CoreException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;

final class ContractBoundaryTest extends TestCase
{
    public function testPublicContractsHaveZeroTwigCoupling(): void
    {
        $srcRoot = dirname(__DIR__, 2) . '/src';
        $pathsToCheck = [];

        foreach (['Contract', 'Navigation', 'Form', 'Http', 'Exception'] as $subDir) {
            $dir = $srcRoot . '/' . $subDir;
            self::assertDirectoryExists($dir);

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $pathsToCheck[] = $file->getPathname();
                }
            }
        }

        self::assertNotEmpty($pathsToCheck);

        foreach ($pathsToCheck as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Twig\\',
                $contents,
                sprintf('File "%s" must not reference any Twig\\* types.', $path),
            );
        }
    }

    public function testPublicSignaturesDoNotLeakTwigTypes(): void
    {
        $classes = [
            TemplateRendererInterface::class,
            AdminMenuProviderInterface::class,
            AdminMenuItem::class,
            FormFieldDescriptor::class,
            SchemaFormMapper::class,
            AdminSecurityHeadersMiddleware::class,
            AdminException::class,
            AdminTemplateException::class,
        ];

        foreach ($classes as $className) {
            $reflection = new ReflectionClass($className);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $returnType = $method->getReturnType();
                if ($returnType instanceof ReflectionNamedType) {
                    self::assertStringNotContainsString('Twig\\', $returnType->getName());
                }

                foreach ($method->getParameters() as $parameter) {
                    $paramType = $parameter->getType();
                    if ($paramType instanceof ReflectionNamedType) {
                        self::assertStringNotContainsString('Twig\\', $paramType->getName());
                    }
                }
            }
        }
    }

    public function testMenuProviderServiceTagAndExceptionHierarchy(): void
    {
        self::assertSame('phrame.admin_menu', AdminMenuProviderInterface::SERVICE_TAG);

        $templateException = new AdminTemplateException('Template not found.');
        self::assertInstanceOf(AdminException::class, $templateException);
        self::assertInstanceOf(CoreException::class, $templateException);
    }
}
