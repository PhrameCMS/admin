<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\SchemaAdminController;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionAuthMiddleware;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Model\UserSession;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ServerRequestInterface;

final class SchemaAdminControllerTest extends TestCase
{
    private Kernel $kernel;
    private OperationBus $operationBus;
    private SchemaAdminController $controller;
    private Psr17Factory $psr17;
    private AuthenticatedActor $adminActor;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();

        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
        ]);
        $this->kernel->boot();

        $container = $this->kernel->container();
        $bus = $container->get(OperationBus::class);
        $controller = $container->get(SchemaAdminController::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(SchemaAdminController::class, $controller);

        $this->operationBus = $bus;
        $this->controller = $controller;
        $this->adminActor = new AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            scopes: ['*'],
            roleIds: ['role_admin'],
            displayName: 'admin',
        );

        $roleRepo = $container->get(RoleRepositoryInterface::class);
        $userRepo = $container->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $now = new DateTimeImmutable('2026-12-14T08:00:00Z', new DateTimeZone('UTC'));
        $roleRepo->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $userRepo->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.test',
            passwordHash: TestPasswordHasher::hash('admin-password'),
            roleIds: ['role_admin'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public function testSchemaPageRendersCollapsibleBundleAndStorageDisclosuresWithCounts(): void
    {
        $context = new ExecutionContext(actor: $this->adminActor, correlationId: 'schema-disclosure-1');

        $this->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'page', 'label' => 'Landing Page'],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'content', 'name' => 'title', 'type' => 'string', 'cardinality' => 1],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'content', 'name' => 'summary', 'type' => 'text', 'cardinality' => 1],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
            ],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'summary',
                'label' => 'Summary',
                'required' => false,
            ],
            context: $context,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'page',
                'field_name' => 'title',
                'label' => 'Page Title',
                'required' => true,
            ],
            context: $context,
        ));

        // 1. With 2 bundles (<= 2), bundle disclosures render open by default with title, machine name, and field counts in <summary>
        $response = $this->controller->index($this->authenticatedRequest('/admin/schema'));
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        self::assertStringContainsString('data-schema-disclosure-controls hidden', $html);
        self::assertStringContainsString('data-schema-expand-all', $html);
        self::assertStringContainsString('data-schema-collapse-all', $html);

        self::assertMatchesRegularExpression(
            '/<details\s+class="schema-bundle-card schema-bundle-disclosure"\s+data-schema-bundle-disclosure\s+open\s*>\s*<summary class="schema-bundle-summary">[\s\S]*?<h4 class="card-title">Article<\/h4>\s*<code>content\.article<\/code>[\s\S]*?<span class="badge badge-neutral">2 fields<\/span>[\s\S]*?<\/summary>/',
            $html,
        );
        self::assertMatchesRegularExpression(
            '/<details\s+class="schema-bundle-card schema-bundle-disclosure"\s+data-schema-bundle-disclosure\s+open\s*>\s*<summary class="schema-bundle-summary">[\s\S]*?<h4 class="card-title">Landing Page<\/h4>\s*<code>content\.page<\/code>[\s\S]*?<span class="badge badge-neutral">1 field<\/span>[\s\S]*?<\/summary>/',
            $html,
        );

        // Reusable Field Storages table is also wrapped in a native <details>/<summary> disclosure
        self::assertMatchesRegularExpression(
            '/<details\s+class="schema-storages-disclosure"\s+data-schema-storages-disclosure\s+open\s*>\s*<summary class="schema-storages-summary">[\s\S]*?Reusable Field Storages[\s\S]*?<span class="badge badge-neutral">2 storages<\/span>[\s\S]*?<\/summary>/',
            $html,
        );

        // 2. Adding a 3rd bundle (> 2) collapses bundle disclosures by default so large schemas stay compact
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'event', 'label' => 'Event'],
            context: $context,
        ));

        $collapsedResponse = $this->controller->index($this->authenticatedRequest('/admin/schema'));
        self::assertSame(200, $collapsedResponse->getStatusCode());
        $collapsedHtml = (string) $collapsedResponse->getBody();

        self::assertSame(3, preg_match_all('/<details\s+class="schema-bundle-card schema-bundle-disclosure"\s+data-schema-bundle-disclosure\s*>/', $collapsedHtml));
        self::assertDoesNotMatchRegularExpression('/data-schema-bundle-disclosure\s+open/', $collapsedHtml);
        self::assertMatchesRegularExpression(
            '/<summary class="schema-bundle-summary">[\s\S]*?<h4 class="card-title">Event<\/h4>\s*<code>content\.event<\/code>[\s\S]*?<span class="badge badge-neutral">0 fields<\/span>[\s\S]*?<\/summary>/',
            $collapsedHtml,
        );
    }

    private function authenticatedRequest(string $path): ServerRequestInterface
    {
        $now = new DateTimeImmutable('2026-12-14T08:00:00Z', new DateTimeZone('UTC'));
        $session = new UserSession(
            id: 'sess_schema_test',
            userId: 'usr_admin',
            tokenHash: 'hash',
            csrfToken: 'csrf_schema_test',
            createdAt: $now,
            expiresAt: $now->modify('+1 hour'),
            lastSeenAt: null,
            revokedAt: null,
        );

        return $this->psr17
            ->createServerRequest('GET', 'http://localhost' . $path)
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $this->adminActor)
            ->withAttribute(SessionAuthMiddleware::SESSION_ATTRIBUTE, $session);
    }
}
