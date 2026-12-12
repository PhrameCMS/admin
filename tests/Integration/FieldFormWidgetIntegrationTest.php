<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Field\Type\AbstractFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;

final class FieldFormWidgetIntegrationTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testCustomWidgetsWithNamespacedTemplatePriorityAndUnregisteredSchemaFallbackEndToEnd(): void
    {
        $widgetTemplatesDir = $this->createTempDir();
        mkdir($widgetTemplatesDir . '/widgets', 0o777, true);
        file_put_contents(
            $widgetTemplatesDir . '/widgets/markdown.html.twig',
            <<<'TWIG'
            <div class="custom-md-widget" data-widget="markdown">
                <label class="form-label" for="field_{{ field.name }}">{{ field.label }}</label>
                <textarea id="field_{{ field.name }}" class="form-textarea" name="fields[{{ field.name }}]" data-editor="md-v2">{{ field.value }}</textarea>
            </div>
            TWIG,
        );

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createCustomFieldsModule($widgetTemplatesDir),
        ]);
        $kernel->boot();

        [$cookie, $csrf] = $this->seedAdminAndLogin($kernel);
        $this->seedPlaceBundle($kernel);

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        // 1. GET create form renders custom color input, namespaced markdown Twig partial (high priority wins),
        //    unregistered geopoint object as JSON textarea, cents as step="1" number, score as step="any" number, and consent checkbox
        $createFormResp = $this->get($httpKernel, '/admin/content/content/place/create', $cookie);
        self::assertSame(200, $createFormResp->getStatusCode());
        $createHtml = (string) $createFormResp->getBody();

        self::assertMatchesRegularExpression('/type="color"[^>]*name="fields\[accent_color\]"/', $createHtml);
        self::assertStringContainsString('data-widget="markdown"', $createHtml);
        self::assertStringContainsString('data-editor="md-v2"', $createHtml);
        self::assertStringContainsString('name="fields[notes]"', $createHtml);
        self::assertMatchesRegularExpression('/class="form-textarea form-textarea-mono"[^>]*id="field_location"[^>]*name="fields\[location\]"/', $createHtml);
        self::assertStringContainsString('Valid JSON object or array.', $createHtml);
        self::assertMatchesRegularExpression('/type="number"[^>]*name="fields\[cents\]"[^>]*step="1"/', $createHtml);
        self::assertMatchesRegularExpression('/type="number"[^>]*name="fields\[score\]"[^>]*step="any"/', $createHtml);
        self::assertMatchesRegularExpression('/type="checkbox"[^>]*name="fields\[consent\]"/', $createHtml);

        // 2. POST invalid custom widget + invalid unregistered object JSON -> 422 with per-field errors & XSS auto-escaped
        $invalidResp = $this->post($httpKernel, '/admin/content/content/place/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Copenhagen HQ',
                'accent_color' => 'not-a-hex',
                'notes' => '<script>alert("md-xss")</script>',
                'location' => '{invalid-json',
                'cents' => '12.5',
            ],
        ]);
        self::assertSame(422, $invalidResp->getStatusCode());
        $invalidHtml = (string) $invalidResp->getBody();
        self::assertStringContainsString('Accent color must be a 6-digit hex value.', $invalidHtml);
        self::assertStringContainsString('contains invalid JSON', $invalidHtml);
        self::assertStringContainsString('must be a valid integer', $invalidHtml);
        self::assertStringNotContainsString('<script>alert("md-xss")</script>', $invalidHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;md-xss&quot;)&lt;/script&gt;', $invalidHtml);

        // 3. POST valid create form -> coerces custom widget + unregistered JSON/int/float/bool cleanly & persists
        $createResp = $this->post($httpKernel, '/admin/content/content/place/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Copenhagen HQ',
                'accent_color' => ' #1A2B3C ',
                'notes' => "# Welcome\n\n**Bold** text",
                'location' => '{"lat": 55.6761, "lng": 12.5683}',
                'cents' => '2500',
                'score' => '4.85',
                'consent' => '1',
            ],
        ]);
        self::assertSame(302, $createResp->getStatusCode());
        $locationHeader = $createResp->getHeaderLine('Location');
        if (preg_match('#/place/(ent_[a-f0-9]+)/edit#', $locationHeader, $match) !== 1) {
            self::fail('Expected created entity ID in redirect Location header, got: ' . $locationHeader);
        }
        $entityId = $match[1];

        $stored = $bus->execute(new OperationRequest('entity.get', ['id' => $entityId], $this->adminContext()));
        $entity = $stored->data['entity'] ?? null;
        self::assertIsArray($entity);
        $fields = $entity['fields'] ?? null;
        self::assertIsArray($fields);

        self::assertSame('#1a2b3c', $fields['accent_color']);
        self::assertSame("# Welcome\n\n**Bold** text", $fields['notes']);
        self::assertSame(['lat' => 55.6761, 'lng' => 12.5683], $fields['location']);
        self::assertSame(2500, $fields['cents']);
        self::assertSame(4.85, $fields['score']);
        self::assertTrue($fields['consent']);

        // 4. GET edit form formats stored values through custom widgets & pretty-JSON fallback
        $editFormResp = $this->get($httpKernel, "/admin/content/content/place/{$entityId}/edit", $cookie);
        self::assertSame(200, $editFormResp->getStatusCode());
        $editHtml = (string) $editFormResp->getBody();

        self::assertStringContainsString('value="#1a2b3c"', $editHtml);
        self::assertStringContainsString('# Welcome', $editHtml);
        self::assertStringContainsString('&quot;lat&quot;: 55.6761', $editHtml);
        self::assertStringContainsString('&quot;lng&quot;: 12.5683', $editHtml);
        self::assertStringContainsString('value="2500"', $editHtml);
        self::assertStringContainsString('value="4.85"', $editHtml);
        self::assertStringContainsString('checked', $editHtml);

        // 5. POST edit form updates geopoint & accent color and unchecks consent
        $editPostResp = $this->post($httpKernel, "/admin/content/content/place/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Aarhus Studio',
                'accent_color' => '#FFCC00',
                'notes' => 'Updated markdown notes',
                'location' => '{"lat": 56.1629, "lng": 10.2039}',
                'cents' => '3000',
                'score' => '5',
                'consent' => '0',
            ],
        ]);
        self::assertSame(302, $editPostResp->getStatusCode());

        $updated = $bus->execute(new OperationRequest('entity.get', ['id' => $entityId], $this->adminContext()));
        $updatedEntity = $updated->data['entity'] ?? null;
        self::assertIsArray($updatedEntity);
        $updatedFields = $updatedEntity['fields'] ?? null;
        self::assertIsArray($updatedFields);

        self::assertSame('#ffcc00', $updatedFields['accent_color']);
        self::assertSame(['lat' => 56.1629, 'lng' => 10.2039], $updatedFields['location']);
        self::assertSame(3000, $updatedFields['cents']);
        self::assertSame(5.0, $updatedFields['score']);
        self::assertFalse($updatedFields['consent']);
    }

    public function testInvalidTaggedFieldWidgetThrowsAdminException(): void
    {
        $brokenKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new class implements ModuleInterface {
                public function name(): string
                {
                    return 'test.broken_widget';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'test.broken_widget.service',
                        static fn(): stdClass => new stdClass(),
                        [FieldFormWidgetInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $brokenKernel->boot();

        try {
            $brokenKernel->container()->get(AdminModule::FORM_MAPPER_SERVICE);
            self::fail('Expected ContainerException wrapping AdminException for invalid tagged field widget.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertStringContainsString(
                'Service tagged "phrame.field_widget" must implement',
                $exception->getMessage(),
            );
        }
    }

    public function testContextAwareMediaPickerWidgetRendersCoercesAndFormatsWithoutAffectingNonMediaReferences(): void
    {
        $mediaTemplatesDir = $this->createTempDir();
        mkdir($mediaTemplatesDir . '/widgets', 0o777, true);
        file_put_contents(
            $mediaTemplatesDir . '/widgets/media_picker.html.twig',
            <<<'TWIG'
            <div class="media-picker-widget" data-media-picker="true" data-target-bundles="{{ field.target_bundles|join(',') }}">
                <label class="form-label" for="field_{{ field.name }}">{{ field.label }}</label>
                <input
                    id="field_{{ field.name }}"
                    class="form-input"
                    type="{{ field.input_type }}"
                    name="fields[{{ field.name }}]"
                    value="{{ field.value }}"
                    data-media-input="1"
                >
            </div>
            TWIG,
        );

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createMediaPickerModule($mediaTemplatesDir),
        ]);
        $kernel->boot();

        [$cookie, $csrf] = $this->seedAdminAndLogin($kernel);

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $ctx = $this->adminContext();

        // Seed media.image, taxonomy.category, and content.article with both a media reference and a taxonomy reference
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'media', 'label' => 'Media'], $ctx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'media', 'id' => 'image', 'label' => 'Image'], $ctx));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'media', 'name' => 'filename', 'type' => 'string', 'cardinality' => 1], $ctx));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'media', 'bundle' => 'image', 'field_name' => 'filename', 'label' => 'Filename', 'required' => true], $ctx));

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], $ctx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'category', 'label' => 'Category'], $ctx));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'name', 'type' => 'string', 'cardinality' => 1], $ctx));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'category', 'field_name' => 'name', 'label' => 'Name', 'required' => true], $ctx));

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], $ctx));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'title', 'type' => 'string', 'cardinality' => 1], $ctx));
        $bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], $ctx));

        $bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'hero_image',
            'type' => 'entity_reference',
            'cardinality' => 1,
            'settings' => [
                'target_entity_type' => 'media',
                'target_bundles' => ['image'],
            ],
        ], $ctx));
        $bus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'hero_image',
            'label' => 'Hero Image',
            'required' => false,
        ], $ctx));

        $bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'category',
            'type' => 'entity_reference',
            'cardinality' => 1,
            'settings' => [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
            ],
        ], $ctx));
        $bus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'category',
            'label' => 'Category',
            'required' => false,
        ], $ctx));

        $mediaEntity = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'media',
            'bundle' => 'image',
            'fields' => ['filename' => 'banner.png'],
        ], $ctx))->data['entity'] ?? null;
        self::assertIsArray($mediaEntity);
        $mediaId = $mediaEntity['id'] ?? null;
        self::assertIsString($mediaId);

        $catEntity = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'taxonomy',
            'bundle' => 'category',
            'fields' => ['name' => 'Engineering'],
        ], $ctx))->data['entity'] ?? null;
        self::assertIsArray($catEntity);
        $catId = $catEntity['id'] ?? null;
        self::assertIsString($catId);

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        // 1. GET create form renders custom media picker for hero_image and standard <select> for category
        $createFormResp = $this->get($httpKernel, '/admin/content/content/article/create', $cookie);
        self::assertSame(200, $createFormResp->getStatusCode());
        $createHtml = (string) $createFormResp->getBody();

        self::assertStringContainsString('data-media-picker="true"', $createHtml);
        self::assertStringContainsString('data-target-bundles="image"', $createHtml);
        self::assertStringContainsString('name="fields[hero_image]"', $createHtml);
        self::assertMatchesRegularExpression('/<select[^>]*name="fields\[category\]"/', $createHtml);
        self::assertStringContainsString(sprintf('<option value="%s">Engineering</option>', $catId), $createHtml);

        // 2. POST invalid media ID triggers custom context-aware widget validation (422)
        $invalidResp = $this->post($httpKernel, '/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Media Article',
                'hero_image' => 'invalid-media-id',
                'category' => $catId,
            ],
        ]);
        self::assertSame(422, $invalidResp->getStatusCode());
        self::assertStringContainsString('Media ID must start with &quot;ent_&quot;.', (string) $invalidResp->getBody());

        // 3. POST valid create coerces hero_image via MediaPickerFieldWidget (strips "media:" prefix + whitespace)
        $createResp = $this->post($httpKernel, '/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Media Article',
                'hero_image' => '  media:' . $mediaId . '  ',
                'category' => $catId,
            ],
        ]);
        self::assertSame(302, $createResp->getStatusCode());
        $locationHeader = $createResp->getHeaderLine('Location');
        if (preg_match('#/article/(ent_[a-f0-9]+)/edit#', $locationHeader, $match) !== 1) {
            self::fail('Expected created article ID in redirect Location header, got: ' . $locationHeader);
        }
        $articleId = $match[1];

        $stored = $bus->execute(new OperationRequest('entity.get', ['id' => $articleId], $ctx));
        $storedEntity = $stored->data['entity'] ?? null;
        self::assertIsArray($storedEntity);
        $storedFields = $storedEntity['fields'] ?? null;
        self::assertIsArray($storedFields);

        self::assertSame($mediaId, $storedFields['hero_image']);
        self::assertSame($catId, $storedFields['category']);

        // 4. GET edit form formats stored hero_image via MediaPickerFieldWidget::formatForForm()
        //    while category stays a standard selected <option>
        $editFormResp = $this->get($httpKernel, "/admin/content/content/article/{$articleId}/edit", $cookie);
        self::assertSame(200, $editFormResp->getStatusCode());
        $editHtml = (string) $editFormResp->getBody();

        self::assertStringContainsString('data-media-picker="true"', $editHtml);
        self::assertStringContainsString('value="media:' . $mediaId . '"', $editHtml);
        self::assertMatchesRegularExpression(
            '/<option value="' . preg_quote($catId, '/') . '" selected>/',
            $editHtml,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function seedAdminAndLogin(Kernel $kernel): array
    {
        $container = $kernel->container();
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $authenticator = $container->get(SessionAuthenticatorInterface::class);

        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $now = new DateTimeImmutable('2026-11-25T12:00:00Z', new DateTimeZone('UTC'));
        $users->save(new User(
            id: 'user_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('secret'),
        ));

        $issued = $authenticator->loginWithPassword('admin', 'secret');

        return [$issued->plaintextToken, $issued->session->csrfToken];
    }

    private function seedPlaceBundle(Kernel $kernel): void
    {
        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $ctx = $this->adminContext();

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'place', 'label' => 'Place'], $ctx));

        $fields = [
            ['name' => 'title', 'type' => 'string', 'label' => 'Title', 'required' => true],
            ['name' => 'accent_color', 'type' => 'hex_color', 'label' => 'Accent Color', 'required' => false],
            ['name' => 'notes', 'type' => 'markdown', 'label' => 'Notes', 'required' => false],
            ['name' => 'location', 'type' => 'geopoint', 'label' => 'Location', 'required' => true],
            ['name' => 'cents', 'type' => 'cents', 'label' => 'Price (Cents)', 'required' => false],
            ['name' => 'score', 'type' => 'decimal_score', 'label' => 'Score', 'required' => false],
            ['name' => 'consent', 'type' => 'consent_flag', 'label' => 'Consent', 'required' => false],
        ];

        foreach ($fields as $field) {
            $bus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $field['name'],
                'type' => $field['type'],
                'cardinality' => 1,
            ], $ctx));

            $bus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'place',
                'field_name' => $field['name'],
                'label' => $field['label'],
                'required' => $field['required'],
            ], $ctx));
        }
    }

    private function adminContext(): ExecutionContext
    {
        return new ExecutionContext(
            actor: new AuthenticatedActor(
                id: 'user_admin',
                type: ActorType::Human,
                roleIds: ['role_admin'],
            ),
            correlationId: 'test-widget-integration',
        );
    }

    private function get(HttpKernel $httpKernel, string $path, string $sessionToken): ResponseInterface
    {
        return $httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(HttpKernel $httpKernel, string $path, string $sessionToken, array $body): ResponseInterface
    {
        return $httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken])
                ->withParsedBody($body),
        );
    }

    private static function createCustomFieldsModule(string $widgetTemplatesDir): ModuleInterface
    {
        return new class ($widgetTemplatesDir) implements ModuleInterface {
            public function __construct(private readonly string $widgetTemplatesDir) {}

            public function name(): string
            {
                return 'test.custom_fields';
            }

            public function dependencies(): array
            {
                return [EntityModule::NAME, AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $templatesDir = $this->widgetTemplatesDir;

                $builder->singleton(
                    'test.custom_fields.template_ns',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($templatesDir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $templatesDir) {}

                        public function namespaces(): array
                        {
                            return ['widgets_mod' => $this->templatesDir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                // Custom field types: hex_color, markdown, geopoint (object), cents (integer), decimal_score (number), consent_flag (boolean)
                $builder->singleton(
                    'test.field_type.color',
                    static fn(): FieldTypeInterface => new readonly class extends AbstractFieldType {
                        public function type(): string
                        {
                            return 'hex_color';
                        }

                        public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
                        {
                            return ['type' => 'string', 'pattern' => '^#[0-9a-f]{6}$'];
                        }

                        public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return is_string($value) ? strtolower($value) : $value;
                        }

                        public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return $value;
                        }
                    },
                    [FieldTypeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.field_type.markdown',
                    static fn(): FieldTypeInterface => new readonly class extends AbstractFieldType {
                        public function type(): string
                        {
                            return 'markdown';
                        }

                        public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
                        {
                            return ['type' => 'string'];
                        }

                        public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return $value;
                        }

                        public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return $value;
                        }
                    },
                    [FieldTypeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.field_type.geopoint',
                    static fn(): FieldTypeInterface => new readonly class extends AbstractFieldType {
                        public function type(): string
                        {
                            return 'geopoint';
                        }

                        public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
                        {
                            return [
                                'type' => 'object',
                                'required' => ['lat', 'lng'],
                                'properties' => [
                                    'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90],
                                    'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
                                ],
                                'additionalProperties' => false,
                            ];
                        }

                        public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
                        }

                        public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return is_string($value) ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : $value;
                        }
                    },
                    [FieldTypeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.field_type.cents',
                    static fn(): FieldTypeInterface => new readonly class extends AbstractFieldType {
                        public function type(): string
                        {
                            return 'cents';
                        }

                        public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
                        {
                            return ['type' => 'integer', 'minimum' => 0];
                        }

                        public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return $value;
                        }

                        public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $value);
                        }
                    },
                    [FieldTypeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.field_type.decimal_score',
                    static fn(): FieldTypeInterface => new readonly class extends AbstractFieldType {
                        public function type(): string
                        {
                            return 'decimal_score';
                        }

                        public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
                        {
                            return ['type' => 'number', 'minimum' => 0, 'maximum' => 5];
                        }

                        public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return $value;
                        }

                        public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return is_float($value) ? $value : (is_numeric($value) ? (float) $value : $value);
                        }
                    },
                    [FieldTypeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.field_type.consent_flag',
                    static fn(): FieldTypeInterface => new readonly class extends AbstractFieldType {
                        public function type(): string
                        {
                            return 'consent_flag';
                        }

                        public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
                        {
                            return ['type' => 'boolean'];
                        }

                        public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return $value;
                        }

                        public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
                        {
                            return (bool) $value;
                        }
                    },
                    [FieldTypeInterface::SERVICE_TAG],
                );

                // Custom widgets: color (built-in control), markdown (low + high priority to verify priority precedence)
                $builder->singleton(
                    'test.widget.color',
                    static fn(): FieldFormWidgetInterface => new class implements FieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return $fieldType === 'hex_color';
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'color';
                        }

                        public function template(): ?string
                        {
                            return null;
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                                return FieldCoercionResult::empty();
                            }

                            if (!is_string($rawValue) || preg_match('/\A#[0-9a-fA-F]{6}\z/', trim($rawValue)) !== 1) {
                                return FieldCoercionResult::errors([
                                    new ValidationError($path, 'Accent color must be a 6-digit hex value.', 'pattern'),
                                ]);
                            }

                            return FieldCoercionResult::value(strtolower(trim($rawValue)));
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return is_string($value) ? strtolower($value) : '';
                        }
                    },
                    [FieldFormWidgetInterface::SERVICE_TAG],
                );

                // Low-priority markdown widget (priority 10)
                $builder->singleton(
                    'test.widget.markdown_low',
                    static fn(): FieldFormWidgetInterface => new class implements FieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return $fieldType === 'markdown';
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'textarea';
                        }

                        public function template(): ?string
                        {
                            return null;
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            return FieldCoercionResult::value('LOW_PRIORITY_SHOULD_NOT_WIN');
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return 'LOW_PRIORITY';
                        }
                    },
                );
                $builder->tag('test.widget.markdown_low', FieldFormWidgetInterface::SERVICE_TAG, priority: 10);

                // High-priority markdown widget (priority 50) with custom namespaced Twig partial
                $builder->singleton(
                    'test.widget.markdown_high',
                    static fn(): FieldFormWidgetInterface => new class implements FieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return $fieldType === 'markdown';
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'textarea';
                        }

                        public function template(): string
                        {
                            return '@widgets_mod/widgets/markdown.html.twig';
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            if ($rawValue === null || (is_string($rawValue) && $rawValue === '')) {
                                return FieldCoercionResult::empty();
                            }

                            if (!is_string($rawValue)) {
                                return FieldCoercionResult::errors([
                                    new ValidationError($path, 'Markdown must be a string.', 'type'),
                                ]);
                            }

                            return FieldCoercionResult::value(str_replace("\r\n", "\n", $rawValue));
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return is_string($value) ? $value : '';
                        }
                    },
                );
                $builder->tag('test.widget.markdown_high', FieldFormWidgetInterface::SERVICE_TAG, priority: 50);
            }

            public function boot(ContainerInterface $container): void {}
        };
    }

    private static function createMediaPickerModule(string $mediaTemplatesDir): ModuleInterface
    {
        return new class ($mediaTemplatesDir) implements ModuleInterface {
            public function __construct(private readonly string $mediaTemplatesDir) {}

            public function name(): string
            {
                return 'test.media_picker';
            }

            public function dependencies(): array
            {
                return [EntityModule::NAME, AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $templatesDir = $this->mediaTemplatesDir;

                $builder->singleton(
                    'test.media_picker.template_ns',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($templatesDir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $templatesDir) {}

                        public function namespaces(): array
                        {
                            return ['media_mod' => $this->templatesDir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.widget.media_picker',
                    static fn(): ContextAwareFieldFormWidgetInterface => new class implements ContextAwareFieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return false;
                        }

                        public function supportsContext(FieldWidgetContext $context): bool
                        {
                            return $context->fieldType === 'entity_reference'
                                && $context->targetEntityType === 'media';
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'text';
                        }

                        public function template(): string
                        {
                            return '@media_mod/widgets/media_picker.html.twig';
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                                return FieldCoercionResult::empty();
                            }

                            if (!is_string($rawValue)) {
                                return FieldCoercionResult::errors([
                                    new ValidationError($path, 'Media ID must be a string.', 'type'),
                                ]);
                            }

                            $normalized = trim($rawValue);
                            if (str_starts_with($normalized, 'media:')) {
                                $normalized = substr($normalized, 6);
                            }

                            if (!str_starts_with($normalized, 'ent_')) {
                                return FieldCoercionResult::errors([
                                    new ValidationError($path, 'Media ID must start with "ent_".', 'pattern'),
                                ]);
                            }

                            return FieldCoercionResult::value($normalized);
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return is_string($value) && $value !== '' ? 'media:' . $value : '';
                        }
                    },
                    [FieldFormWidgetInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };
    }

    public function testCustomWidgetsOverrideBuiltInUrlEmailAndColorRenderingAndCoercionEndToEnd(): void
    {
        // Verify custom widget override on built-in url, email, and color field types
        $customHtml5TemplatesDir = $this->createTempDir();
        mkdir($customHtml5TemplatesDir . '/widgets', 0o777, true);
        file_put_contents(
            $customHtml5TemplatesDir . '/widgets/custom_url.html.twig',
            '<div data-custom-url-widget="1"><input type="text" name="fields[{{ field.name }}]" value="{{ field.value }}"></div>',
        );
        file_put_contents(
            $customHtml5TemplatesDir . '/widgets/custom_email.html.twig',
            '<div data-custom-email-widget="1"><input type="text" name="fields[{{ field.name }}]" value="{{ field.value }}"></div>',
        );
        file_put_contents(
            $customHtml5TemplatesDir . '/widgets/custom_color.html.twig',
            '<div data-custom-color-widget="1"><input type="text" name="fields[{{ field.name }}]" value="{{ field.value }}"></div>',
        );

        $overrideKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new class ($customHtml5TemplatesDir) implements ModuleInterface {
                public function __construct(private readonly string $templatesDir) {}

                public function name(): string
                {
                    return 'test.override_html5_widgets';
                }

                public function dependencies(): array
                {
                    return [EntityModule::NAME, AdminModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $templatesDir = $this->templatesDir;

                    $builder->singleton(
                        'test.override_html5.ns',
                        static fn(): AdminTemplateNamespaceProviderInterface => new class ($templatesDir) implements AdminTemplateNamespaceProviderInterface {
                            public function __construct(private readonly string $dir) {}

                            public function namespaces(): array
                            {
                                return ['html5_override' => $this->dir];
                            }
                        },
                        [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                    );

                    foreach (['url', 'email', 'color'] as $type) {
                        $builder->singleton(
                            'test.override_widget.' . $type,
                            static fn(): FieldFormWidgetInterface => new class ($type) implements FieldFormWidgetInterface {
                                public function __construct(private readonly string $type) {}

                                public function supports(string $fieldType): bool
                                {
                                    return $fieldType === $this->type;
                                }

                                public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                                {
                                    return 'text';
                                }

                                public function template(): string
                                {
                                    return sprintf('@html5_override/widgets/custom_%s.html.twig', $this->type);
                                }

                                public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                                {
                                    if (!is_string($rawValue) || trim($rawValue) === '') {
                                        return FieldCoercionResult::empty();
                                    }

                                    $trimmed = trim($rawValue);

                                    return match ($this->type) {
                                        'url' => FieldCoercionResult::value(str_starts_with($trimmed, 'https://') ? $trimmed : 'https://' . $trimmed),
                                        'email' => FieldCoercionResult::value(strtolower($trimmed)),
                                        default => FieldCoercionResult::value(strtolower(str_starts_with($trimmed, '#') ? $trimmed : '#' . $trimmed)),
                                    };
                                }

                                public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                                {
                                    return is_string($value) ? $value : '';
                                }
                            },
                            [FieldFormWidgetInterface::SERVICE_TAG],
                        );
                    }
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $overrideKernel->boot();

        [$overrideCookie, $overrideCsrf] = $this->seedAdminAndLogin($overrideKernel);
        $overrideBus = $overrideKernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $overrideBus);
        $overrideHttp = $overrideKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $overrideHttp);
        $overrideCtx = $this->adminContext();

        $overrideBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $overrideCtx));
        $overrideBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'card', 'label' => 'Card'], $overrideCtx));
        foreach (['website' => 'url', 'contact' => 'email', 'tint' => 'color'] as $name => $type) {
            $overrideBus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $name,
                'type' => $type,
                'cardinality' => 1,
            ], $overrideCtx));
            $overrideBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'card',
                'field_name' => $name,
                'label' => ucfirst($name),
                'required' => false,
            ], $overrideCtx));
        }

        $overrideFormHtml = (string) $this->get($overrideHttp, '/admin/content/content/card/create', $overrideCookie)->getBody();
        self::assertStringContainsString('data-custom-url-widget="1"', $overrideFormHtml);
        self::assertStringContainsString('data-custom-email-widget="1"', $overrideFormHtml);
        self::assertStringContainsString('data-custom-color-widget="1"', $overrideFormHtml);
        self::assertStringNotContainsString('data-color-field="optional"', $overrideFormHtml);

        $overridePost = $this->post($overrideHttp, '/admin/content/content/card/create', $overrideCookie, [
            '_csrf' => $overrideCsrf,
            'fields' => [
                'website' => 'phrame.example.com',
                'contact' => 'HELLO@PHRAME.EXAMPLE.COM',
                'tint' => 'FF5500',
            ],
        ]);
        self::assertSame(302, $overridePost->getStatusCode());
        $overrideLoc = $overridePost->getHeaderLine('Location');
        if (preg_match('#/card/(ent_[a-f0-9]+)/edit#', $overrideLoc, $overrideMatch) !== 1) {
            self::fail('Expected created card ID in Location header, got: ' . $overrideLoc);
        }

        $savedCard = $overrideBus->execute(new OperationRequest('entity.get', ['id' => $overrideMatch[1]], $overrideCtx));
        $cardEntity = $savedCard->data['entity'] ?? null;
        self::assertIsArray($cardEntity);
        self::assertIsArray($cardEntity['fields'] ?? null);
        self::assertSame('https://phrame.example.com', $cardEntity['fields']['website']);
        self::assertSame('hello@phrame.example.com', $cardEntity['fields']['contact']);
        self::assertSame('#ff5500', $cardEntity['fields']['tint']);
    }

    public function testRepeaterItemFieldFormWidgetIntegratesWithBuiltInRepeaterAndPreservesFullControlTemplate(): void
    {
        $widgetTemplatesDir = $this->createTempDir();
        mkdir($widgetTemplatesDir . '/widgets', 0o777, true);

        // Item partial used inside built-in [data-repeater] rows and <template data-repeater-template>
        file_put_contents(
            $widgetTemplatesDir . '/widgets/tag_item.html.twig',
            <<<'TWIG'
            <div class="acme-tag-item" data-acme-tag-item data-is-template="{{ is_template ? '1' : '0' }}">
                <input
                    class="form-input"
                    type="text"
                    {% if input_id is not null %}id="{{ input_id }}"{% endif %}
                    {% if aria_label is not null %}aria-label="{{ aria_label }}"{% endif %}
                    name="{{ input_name }}"
                    value="{{ item_value }}"
                    placeholder="tag-slug"
                >
            </div>
            TWIG,
        );

        // Full-control template for single-value mode of the same widget (verifies template() still runs for single-value)
        file_put_contents(
            $widgetTemplatesDir . '/widgets/tag_single.html.twig',
            <<<'TWIG'
            <div class="acme-tag-single" data-acme-tag-single="1">
                <label class="form-label" for="field_{{ field.name }}">{{ field.label }}</label>
                <input id="field_{{ field.name }}" class="form-input" type="text" name="fields[{{ field.name }}]" value="{{ field.value }}">
            </div>
            TWIG,
        );

        // Full-control multi-value widget (does NOT implement RepeaterItemFieldFormWidgetInterface)
        file_put_contents(
            $widgetTemplatesDir . '/widgets/full_multi.html.twig',
            <<<'TWIG'
            <div class="acme-full-multi" data-acme-full-multi="1">
                <label class="form-label" for="field_{{ field.name }}">{{ field.label }}</label>
                <input id="field_{{ field.name }}" class="form-input" type="text" name="fields[{{ field.name }}][]" value="{{ field.values|first|default('') }}">
            </div>
            TWIG,
        );

        $repeaterModule = new class ($widgetTemplatesDir) implements ModuleInterface {
            public function __construct(private readonly string $templatesDir) {}

            public function name(): string
            {
                return 'test.repeater_widgets';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $dir = $this->templatesDir;

                $builder->singleton(
                    'test.repeater_widgets.ns',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($dir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $dir) {}

                        public function namespaces(): array
                        {
                            return ['acme_repeater' => $this->dir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                // 1. RepeaterItemFieldFormWidgetInterface for "string" field with name-scoped context:
                //    - tags (multiple, cardinality 3): uses itemTemplate() inside built-in [data-repeater]
                //    - primary_tag (single): uses template()
                $builder->singleton(
                    'test.repeater_widgets.tag_widget',
                    static fn(): RepeaterItemFieldFormWidgetInterface => new class implements
                        ContextAwareFieldFormWidgetInterface,
                        RepeaterItemFieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return false;
                        }

                        public function supportsContext(FieldWidgetContext $context): bool
                        {
                            return in_array($context->fieldName, ['tags', 'primary_tag'], true);
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'text';
                        }

                        public function template(): string
                        {
                            return '@acme_repeater/widgets/tag_single.html.twig';
                        }

                        public function itemTemplate(): string
                        {
                            return '@acme_repeater/widgets/tag_item.html.twig';
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            if ($rawValue === null) {
                                return FieldCoercionResult::empty();
                            }

                            if (!is_string($rawValue)) {
                                return FieldCoercionResult::errors([
                                    new ValidationError($path, 'Tag must be a string.', 'type'),
                                ]);
                            }

                            $normalized = strtolower(trim($rawValue));
                            if ($normalized === '') {
                                return FieldCoercionResult::empty();
                            }

                            if (preg_match('/\A[a-z0-9-]+\z/', $normalized) !== 1) {
                                return FieldCoercionResult::errors([
                                    new ValidationError($path, 'Tag must contain only lowercase letters, numbers, and hyphens.', 'pattern'),
                                ]);
                            }

                            return FieldCoercionResult::value($normalized);
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return is_string($value) ? $value : '';
                        }
                    },
                    [FieldFormWidgetInterface::SERVICE_TAG],
                );

                // 2. RepeaterItemFieldFormWidgetInterface with template() === null: falls back to itemTemplate() on single-value too
                $builder->singleton(
                    'test.repeater_widgets.item_only_widget',
                    static fn(): RepeaterItemFieldFormWidgetInterface => new class implements
                        ContextAwareFieldFormWidgetInterface,
                        RepeaterItemFieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return false;
                        }

                        public function supportsContext(FieldWidgetContext $context): bool
                        {
                            return $context->fieldName === 'solo_tag';
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'text';
                        }

                        public function template(): ?string
                        {
                            return null;
                        }

                        public function itemTemplate(): string
                        {
                            return '@acme_repeater/widgets/tag_item.html.twig';
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            $trimmed = is_string($rawValue) ? strtolower(trim($rawValue)) : '';

                            return $trimmed === '' ? FieldCoercionResult::empty() : FieldCoercionResult::value($trimmed);
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return is_string($value) ? $value : '';
                        }
                    },
                    [FieldFormWidgetInterface::SERVICE_TAG],
                );

                // 3. Classic full-control widget (does NOT implement RepeaterItemFieldFormWidgetInterface) on multi-value field
                $builder->singleton(
                    'test.repeater_widgets.full_multi_widget',
                    static fn(): FieldFormWidgetInterface => new class implements ContextAwareFieldFormWidgetInterface {
                        public function supports(string $fieldType): bool
                        {
                            return false;
                        }

                        public function supportsContext(FieldWidgetContext $context): bool
                        {
                            return $context->fieldName === 'custom_list';
                        }

                        public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
                        {
                            return 'text';
                        }

                        public function template(): string
                        {
                            return '@acme_repeater/widgets/full_multi.html.twig';
                        }

                        public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                        {
                            $trimmed = is_string($rawValue) ? trim($rawValue) : '';

                            return $trimmed === '' ? FieldCoercionResult::empty() : FieldCoercionResult::value($trimmed);
                        }

                        public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                        {
                            return is_string($value) ? $value : '';
                        }
                    },
                    [FieldFormWidgetInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $repeaterModule,
        ]);
        $kernel->boot();

        [$cookie, $csrf] = $this->seedAdminAndLogin($kernel);
        $bus = $kernel->container()->get(OperationBus::class);
        $http = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(HttpKernel::class, $http);
        $ctx = $this->adminContext();

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'post', 'label' => 'Post'], $ctx));

        foreach ([
            ['name' => 'tags', 'label' => 'Tags', 'cardinality' => 3],
            ['name' => 'primary_tag', 'label' => 'Primary Tag', 'cardinality' => 1],
            ['name' => 'solo_tag', 'label' => 'Solo Tag', 'cardinality' => 1],
            ['name' => 'custom_list', 'label' => 'Custom List', 'cardinality' => -1],
        ] as $def) {
            $bus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $def['name'],
                'type' => 'string',
                'cardinality' => $def['cardinality'],
            ], $ctx));
            $bus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'post',
                'field_name' => $def['name'],
                'label' => $def['label'],
                'required' => false,
            ], $ctx));
        }

        // 1. GET create form verifies:
        //    - tags uses built-in [data-repeater data-repeater-max="3"] with item partial in both row and <template>
        //    - primary_tag uses full single-value template()
        //    - solo_tag uses itemTemplate() fallback on single-value field
        //    - custom_list preserves full-control template() (no [data-repeater] wrapper inside custom_list)
        $createResp = $this->get($http, '/admin/content/content/post/create', $cookie);
        self::assertSame(200, $createResp->getStatusCode());
        $createHtml = (string) $createResp->getBody();

        self::assertStringContainsString('data-repeater data-repeater-max="3"', $createHtml);
        self::assertStringContainsString('data-acme-tag-item data-is-template="0"', $createHtml);
        self::assertStringContainsString('data-acme-tag-item data-is-template="1"', $createHtml);
        self::assertStringContainsString('name="fields[tags][]"', $createHtml);
        self::assertStringContainsString('data-repeater-add', $createHtml);
        self::assertStringContainsString('data-repeater-remove', $createHtml);
        self::assertStringContainsString('data-acme-tag-single="1"', $createHtml);
        self::assertStringContainsString('name="fields[solo_tag]"', $createHtml);
        self::assertStringContainsString('data-acme-full-multi="1"', $createHtml);

        // 2. POST invalid multi-value custom widget item -> 422 with per-field validation error & XSS escaping
        $invalidPost = $this->post($http, '/admin/content/content/post/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'tags' => ['valid-tag', '<script>alert(1)</script>'],
            ],
        ]);
        self::assertSame(422, $invalidPost->getStatusCode());
        $invalidHtml = (string) $invalidPost->getBody();
        self::assertStringContainsString('Tag must contain only lowercase letters, numbers, and hyphens.', $invalidHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $invalidHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $invalidHtml);

        // 3. POST valid multi-value submission -> coerces each repeater item via custom widget & persists
        $validPost = $this->post($http, '/admin/content/content/post/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'tags' => [' PHP ', 'Twig-3', ''],
                'primary_tag' => ' CMS ',
                'solo_tag' => ' SOLO ',
                'custom_list' => ['Alpha'],
            ],
        ]);
        self::assertSame(302, $validPost->getStatusCode());
        $loc = $validPost->getHeaderLine('Location');
        if (preg_match('#/post/(ent_[a-f0-9]+)/edit#', $loc, $match) !== 1) {
            self::fail('Expected created post ID in Location header, got: ' . $loc);
        }

        $saved = $bus->execute(new OperationRequest('entity.get', ['id' => $match[1]], $ctx));
        $savedEntity = $saved->data['entity'] ?? null;
        self::assertIsArray($savedEntity);
        self::assertIsArray($savedEntity['fields'] ?? null);
        self::assertSame(['php', 'twig-3'], $savedEntity['fields']['tags']);
        self::assertSame('cms', $savedEntity['fields']['primary_tag']);
        self::assertSame('solo', $savedEntity['fields']['solo_tag']);
        self::assertSame(['Alpha'], $savedEntity['fields']['custom_list']);

        // 4. GET edit form renders both persisted repeater items inside [data-repeater] rows
        $editResp = $this->get($http, "/admin/content/content/post/{$match[1]}/edit", $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();
        self::assertStringContainsString('value="php"', $editHtml);
        self::assertStringContainsString('value="twig-3"', $editHtml);
        self::assertStringContainsString('value="cms"', $editHtml);
        self::assertStringContainsString('value="solo"', $editHtml);
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_widget_' . bin2hex(random_bytes(8));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                unlink($path);
            } else {
                self::removeDirectory($path);
            }
        }

        rmdir($dir);
    }
}
