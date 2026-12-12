<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\EntityReferenceOptions;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;

final class EntityReferenceFormIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private OperationBus $operationBus;
    private Psr17Factory $psr17;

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

        $httpKernel = $this->kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->httpKernel = $httpKernel;

        $bus = $this->kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $this->operationBus = $bus;

        $this->seedUsersAndRoles();
    }

    public function testSingleValueEntityReferenceRendersSelectWithEscapedLabelsAndRoundTripsCreateAndEdit(): void
    {
        [$dogBreedsId, $dogCareId, $xssCatId] = $this->seedTaxonomyAndArticleSchema(
            categoryRequired: true,
            includeMultiCategories: false,
        );
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET create form renders <select> with placeholder and human-readable target labels (XSS escaped)
        $createFormResp = $this->get('/admin/content/content/article/create', $cookie);
        self::assertSame(200, $createFormResp->getStatusCode());
        self::assertSecurityHeadersPresent($createFormResp);
        $createHtml = (string) $createFormResp->getBody();

        self::assertMatchesRegularExpression('/<select[^>]*id="field_category"[^>]*name="fields\[category\]"[^>]*required/', $createHtml);
        self::assertStringContainsString('<option value="">— Select —</option>', $createHtml);
        self::assertStringContainsString(sprintf('<option value="%s">Dog Breeds</option>', $dogBreedsId), $createHtml);
        self::assertStringContainsString(sprintf('<option value="%s">Dog Care</option>', $dogCareId), $createHtml);
        self::assertStringNotContainsString('<script>alert("cat-xss")</script>', $createHtml);
        self::assertStringContainsString(
            sprintf('<option value="%s">&lt;script&gt;alert(&quot;cat-xss&quot;)&lt;/script&gt;</option>', $xssCatId),
            $createHtml,
        );

        // 2. POST create with selected category ID persists cleanly via entity.create
        $createResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Choosing a Puppy',
                'category' => $dogBreedsId,
            ],
        ]);
        self::assertSame(302, $createResp->getStatusCode());
        $location = $createResp->getHeaderLine('Location');
        if (preg_match('#/article/(ent_[a-f0-9]+)/edit#', $location, $match) !== 1) {
            self::fail('Expected created article ID in redirect Location header, got: ' . $location);
        }
        $articleId = $match[1];

        $stored = $this->fetchEntityFields($articleId);
        self::assertSame($dogBreedsId, $stored['category']);

        // 3. GET edit form pre-selects Dog Breeds and omits empty placeholder for selected required field
        $editFormResp = $this->get("/admin/content/content/article/{$articleId}/edit", $cookie);
        self::assertSame(200, $editFormResp->getStatusCode());
        $editHtml = (string) $editFormResp->getBody();

        self::assertStringContainsString(
            sprintf('<option value="%s" selected>Dog Breeds</option>', $dogBreedsId),
            $editHtml,
        );
        self::assertStringContainsString(
            sprintf('<option value="%s">Dog Care</option>', $dogCareId),
            $editHtml,
        );
        self::assertDoesNotMatchRegularExpression('/<select[^>]*name="fields\[category\]"[^>]*>\s*<option value="">/', $editHtml);

        // 4. POST edit updates category to Dog Care via entity.update
        $updateResp = $this->post("/admin/content/content/article/{$articleId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Choosing a Puppy',
                'category' => $dogCareId,
            ],
        ]);
        self::assertSame(302, $updateResp->getStatusCode());

        $updated = $this->fetchEntityFields($articleId);
        self::assertSame($dogCareId, $updated['category']);
    }

    public function testMultiValueEntityReferenceRendersSelectableRowsAndCoercesMultipleAndEmptySubmissions(): void
    {
        [$dogBreedsId, $dogCareId] = $this->seedTaxonomyAndArticleSchema(
            categoryRequired: false,
            includeMultiCategories: true,
        );
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET create form renders repeater select rows + repeater template for multi-value entity_reference
        $createFormResp = $this->get('/admin/content/content/article/create', $cookie);
        self::assertSame(200, $createFormResp->getStatusCode());
        $createHtml = (string) $createFormResp->getBody();

        self::assertStringContainsString('data-field-name="related_categories"', $createHtml);
        self::assertMatchesRegularExpression('/<select[^>]*id="field_related_categories_0"[^>]*name="fields\[related_categories\]\[\]"/', $createHtml);
        self::assertStringContainsString('<template data-repeater-template>', $createHtml);
        self::assertStringContainsString(sprintf('<option value="%s">Dog Breeds</option>', $dogBreedsId), $createHtml);
        self::assertStringContainsString(sprintf('<option value="%s">Dog Care</option>', $dogCareId), $createHtml);

        // 2. Empty optional multi-value submission omits related_categories cleanly
        $emptySubmitResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Uncategorized Article',
                'category' => '',
                'related_categories' => [''],
            ],
        ]);
        self::assertSame(302, $emptySubmitResp->getStatusCode());
        if (preg_match('#/article/(ent_[a-f0-9]+)/edit#', $emptySubmitResp->getHeaderLine('Location'), $emptyMatch) !== 1) {
            self::fail('Expected created article ID for empty optional submission.');
        }
        $emptyFields = $this->fetchEntityFields($emptyMatch[1]);
        self::assertArrayNotHasKey('category', $emptyFields);
        self::assertArrayNotHasKey('related_categories', $emptyFields);

        // 3. Multiple selected IDs coerce cleanly to list<string> (skipping blank repeater rows)
        $multiSubmitResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Multi-Category Guide',
                'category' => $dogBreedsId,
                'related_categories' => [$dogBreedsId, '', $dogCareId],
            ],
        ]);
        self::assertSame(302, $multiSubmitResp->getStatusCode());
        if (preg_match('#/article/(ent_[a-f0-9]+)/edit#', $multiSubmitResp->getHeaderLine('Location'), $multiMatch) !== 1) {
            self::fail('Expected created article ID for multi-value submission.');
        }
        $articleId = $multiMatch[1];

        $storedFields = $this->fetchEntityFields($articleId);
        self::assertSame($dogBreedsId, $storedFields['category']);
        self::assertSame([$dogBreedsId, $dogCareId], $storedFields['related_categories']);

        // 4. GET edit form pre-selects both stored IDs in separate repeater select rows
        $editResp = $this->get("/admin/content/content/article/{$articleId}/edit", $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();
        self::assertStringContainsString(sprintf('<option value="%s" selected>Dog Breeds</option>', $dogBreedsId), $editHtml);
        self::assertStringContainsString(sprintf('<option value="%s" selected>Dog Care</option>', $dogCareId), $editHtml);

        // 5. Clearing optional multi-value reference on edit removes stored field cleanly
        $clearResp = $this->post("/admin/content/content/article/{$articleId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Multi-Category Guide',
                'category' => '',
                'related_categories' => [''],
            ],
        ]);
        self::assertSame(302, $clearResp->getStatusCode());

        $clearedFields = $this->fetchEntityFields($articleId);
        self::assertArrayNotHasKey('category', $clearedFields);
        self::assertArrayNotHasKey('related_categories', $clearedFields);
    }

    public function testRbacFallbackRendersTextInputWithout403WhenEditorLacksTargetBundleReadPermission(): void
    {
        [$dogBreedsId] = $this->seedTaxonomyAndArticleSchema(
            categoryRequired: false,
            includeMultiCategories: true,
        );

        // Admin creates an article referencing Dog Breeds so we can also verify edit page fallback
        $created = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'fields' => [
                'title' => 'Existing Article',
                'category' => $dogBreedsId,
                'related_categories' => [$dogBreedsId],
            ],
        ], $this->adminContext()));
        $createdEntity = $created->data['entity'] ?? null;
        self::assertIsArray($createdEntity);
        $articleId = $createdEntity['id'] ?? null;
        self::assertIsString($articleId);

        // Editor has schema.read + content.article.read/create/update, but NO taxonomy.category.read
        [$editorCookie, $editorCsrf] = $this->login('article_editor', 'editor-password');

        // 1. GET create returns 200 OK with <input type="text"> fallback and zero leaked category labels
        $createResp = $this->get('/admin/content/content/article/create', $editorCookie);
        self::assertSame(200, $createResp->getStatusCode());
        self::assertSecurityHeadersPresent($createResp);
        $createHtml = (string) $createResp->getBody();

        self::assertMatchesRegularExpression('/<input[^>]*id="field_category"[^>]*type="text"[^>]*name="fields\[category\]"/', $createHtml);
        self::assertMatchesRegularExpression('/<input[^>]*id="field_related_categories_0"[^>]*type="text"[^>]*name="fields\[related_categories\]\[\]"/', $createHtml);
        self::assertStringNotContainsString('<select', preg_replace('#<select[^>]*id="content_state".*?</select>#s', '', $createHtml) ?? '');
        self::assertStringNotContainsString('Dog Breeds', $createHtml);
        self::assertStringNotContainsString('Dog Care', $createHtml);
        self::assertStringContainsString('read permission required for dropdown options', $createHtml);

        // 2. GET edit returns 200 OK with <input type="text"> preserving existing category ID
        $editResp = $this->get("/admin/content/content/article/{$articleId}/edit", $editorCookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();

        self::assertMatchesRegularExpression(
            sprintf('/<input[^>]*id="field_category"[^>]*type="text"[^>]*name="fields\[category\]"[^>]*value="%s"/', preg_quote($dogBreedsId, '/')),
            $editHtml,
        );
        self::assertStringNotContainsString('Dog Breeds', $editHtml);

        // 3. Editor can still submit create form manually using known entity ID
        $submitResp = $this->post('/admin/content/content/article/create', $editorCookie, [
            '_csrf' => $editorCsrf,
            'fields' => [
                'title' => 'Created Without Category Read',
                'category' => $dogBreedsId,
            ],
        ]);
        self::assertSame(302, $submitResp->getStatusCode());
    }

    public function testPreservedValueEdgeCasesWhenTargetExceedsInlineCapAndWhenOutsideSelectOptions(): void
    {
        $ctx = $this->adminContext();
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'taxonomy', 'id' => 'category', 'label' => 'Category'], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'taxonomy',
            'name' => 'name',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'taxonomy',
            'bundle' => 'category',
            'field_name' => 'name',
            'label' => 'Name',
            'required' => true,
        ], $ctx));

        // Create 102 target categories (> 100 cap). First created ID is outside the top-100 page if list returns 100.
        $categoryIds = [];
        for ($i = 1; $i <= 102; $i++) {
            $res = $this->operationBus->execute(new OperationRequest('entity.create', [
                'entity_type' => 'taxonomy',
                'bundle' => 'category',
                'fields' => ['name' => sprintf('Category %03d', $i)],
            ], $ctx));
            $entity = $res->data['entity'] ?? null;
            self::assertIsArray($entity);
            $catId = $entity['id'] ?? null;
            self::assertIsString($catId);
            $categoryIds[] = $catId;
        }

        // Verify which category IDs are on the first page of 100 and pick one strictly outside that page
        $firstPage = $this->operationBus->execute(new OperationRequest('entity.list', [
            'entity_type' => 'taxonomy',
            'bundle' => 'category',
            'sort' => [['field' => 'updated_at', 'direction' => 'desc']],
            'limit' => 100,
            'offset' => 0,
        ], $ctx));
        $firstPageItems = is_array($firstPage->data['items'] ?? null) ? $firstPage->data['items'] : [];
        $firstPageIds = [];
        foreach ($firstPageItems as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $firstPageIds[$item['id']] = true;
            }
        }

        $outsidePageId = null;
        foreach ($categoryIds as $candidateId) {
            if (!isset($firstPageIds[$candidateId])) {
                $outsidePageId = $candidateId;
                break;
            }
        }
        self::assertNotNull($outsidePageId, 'Expected at least one category ID outside the first 100 page.');

        // Create article bundle with single & multi entity_reference fields
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'category',
            'type' => 'entity_reference',
            'cardinality' => 1,
            'settings' => [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
            ],
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'related_categories',
            'type' => 'entity_reference',
            'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
            'settings' => [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
            ],
        ], $ctx));

        foreach ([
            ['title', 'Title', true],
            ['category', 'Category', true],
            ['related_categories', 'Related Categories', false],
        ] as [$name, $label, $required]) {
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => $name,
                'label' => $label,
                'required' => $required,
            ], $ctx));
        }

        $created = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'fields' => [
                'title' => 'Outside First Page Reference',
                'category' => $outsidePageId,
                'related_categories' => [$outsidePageId],
            ],
        ], $ctx));
        $createdEntity = $created->data['entity'] ?? null;
        self::assertIsArray($createdEntity);
        $articleId = $createdEntity['id'] ?? null;
        self::assertIsString($articleId);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET edit renders text input + bounded <datalist> (100 suggestions) while preserving the outside-page ID
        $editResp = $this->get("/admin/content/content/article/{$articleId}/edit", $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();

        self::assertMatchesRegularExpression(
            sprintf(
                '/<input[^>]*id="field_category"[^>]*type="text"[^>]*name="fields\[category\]"[^>]*value="%s"[^>]*list="field_category_options"/',
                preg_quote($outsidePageId, '/'),
            ),
            $editHtml,
        );
        self::assertStringContainsString('<datalist id="field_category_options">', $editHtml);
        self::assertStringContainsString('<datalist id="field_related_categories_options">', $editHtml);
        self::assertStringContainsString('Showing 100 of 102 taxonomy (category) targets.', $editHtml);

        // Verify datalist is strictly bounded to 100 options (not 102)
        if (preg_match('#<datalist id="field_category_options">(.*?)</datalist>#s', $editHtml, $datalistMatch) !== 1) {
            self::fail('Expected category datalist in rendered HTML.');
        }
        self::assertSame(100, substr_count($datalistMatch[1], '<option '));

        // 2. Saving edit form without altering the preserved ID keeps it intact without data loss
        $saveResp = $this->post("/admin/content/content/article/{$articleId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Updated Title Keeping Outside Ref',
                'category' => $outsidePageId,
                'related_categories' => [$outsidePageId],
            ],
        ]);
        self::assertSame(302, $saveResp->getStatusCode());

        $updatedFields = $this->fetchEntityFields($articleId);
        self::assertSame('Updated Title Keeping Outside Ref', $updatedFields['title']);
        self::assertSame($outsidePageId, $updatedFields['category']);
        self::assertSame([$outsidePageId], $updatedFields['related_categories']);

        // 3. Select-mode preserved fallback option: when stored value is absent from loaded select options,
        //    partials/form_fields.html.twig renders it as a selected fallback <option> so editing never drops it.
        $renderer = $this->kernel->container()->get(AdminModule::RENDERER_SERVICE);
        self::assertInstanceOf(TemplateRendererInterface::class, $renderer);

        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor(
                name: 'category',
                label: 'Category',
                fieldType: 'entity_reference',
                inputType: 'text',
                required: true,
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
        ];
        $fieldViews = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: ['category' => 'ent_preserved_999'],
            referenceOptions: [
                'category' => EntityReferenceOptions::select([
                    ['value' => 'ent_cat_1', 'label' => 'Dog Breeds (ent_cat_1)'],
                ]),
            ],
        );

        $renderedPartial = $renderer->render('partials/form_fields.html.twig', ['fields' => $fieldViews]);
        self::assertStringContainsString(
            '<option value="ent_preserved_999" selected>ent_preserved_999 (current value)</option>',
            $renderedPartial,
        );
        self::assertStringContainsString(
            '<option value="ent_cat_1">Dog Breeds (ent_cat_1)</option>',
            $renderedPartial,
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function seedTaxonomyAndArticleSchema(bool $categoryRequired, bool $includeMultiCategories): array
    {
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('entity_type.create', [
            'id' => 'taxonomy',
            'label' => 'Taxonomy',
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'taxonomy',
            'id' => 'category',
            'label' => 'Category',
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'taxonomy',
            'name' => 'name',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'taxonomy',
            'bundle' => 'category',
            'field_name' => 'name',
            'label' => 'Name',
            'required' => true,
        ], $ctx));

        $dogBreedsId = $this->createCategory('Dog Breeds');
        $dogCareId = $this->createCategory('Dog Care');
        $xssCatId = $this->createCategory('<script>alert("cat-xss")</script>');

        $this->operationBus->execute(new OperationRequest('entity_type.create', [
            'id' => 'content',
            'label' => 'Content',
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
        ], $ctx));

        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Title',
            'required' => true,
        ], $ctx));

        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'category',
            'type' => 'entity_reference',
            'cardinality' => 1,
            'settings' => [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
            ],
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'category',
            'label' => 'Category',
            'required' => $categoryRequired,
        ], $ctx));

        if ($includeMultiCategories) {
            $this->operationBus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => 'related_categories',
                'type' => 'entity_reference',
                'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
                'settings' => [
                    'target_entity_type' => 'taxonomy',
                    'target_bundles' => ['category'],
                ],
            ], $ctx));
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'related_categories',
                'label' => 'Related Categories',
                'required' => false,
            ], $ctx));
        }

        return [$dogBreedsId, $dogCareId, $xssCatId];
    }

    private function createCategory(string $name): string
    {
        $res = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'taxonomy',
            'bundle' => 'category',
            'fields' => ['name' => $name],
        ], $this->adminContext()));

        $entity = $res->data['entity'] ?? null;
        self::assertIsArray($entity);
        $id = $entity['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchEntityFields(string $id): array
    {
        $res = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $id], $this->adminContext()));
        $entity = $res->data['entity'] ?? null;
        self::assertIsArray($entity);
        $fields = $entity['fields'] ?? null;
        self::assertIsArray($fields);

        /** @var array<string, mixed> $typed */
        $typed = $fields;

        return $typed;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username, string $password): array
    {
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        $issued = $authenticator->loginWithPassword($username, $password);

        return [$issued->plaintextToken, $issued->session->csrfToken];
    }

    private function get(string $path, string $sessionToken): ResponseInterface
    {
        return $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, string $sessionToken, array $body): ResponseInterface
    {
        return $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken])
                ->withParsedBody($body),
        );
    }

    private function adminContext(): ExecutionContext
    {
        return new ExecutionContext(
            actor: new AuthenticatedActor(
                id: 'user_admin',
                type: ActorType::Human,
                roleIds: ['role_admin'],
            ),
            correlationId: 'test-entity-ref-seed',
        );
    }

    private function seedUsersAndRoles(): void
    {
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);

        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(
            id: 'role_article_editor',
            name: 'article_editor',
            label: 'Article Editor',
            permissions: [
                'schema.read',
                'entity.content.article.read',
                'entity.content.article.create',
                'entity.content.article.update',
            ],
        ));

        $now = new DateTimeImmutable('2026-11-28T06:00:00Z', new DateTimeZone('UTC'));

        $users->save(new User(
            id: 'user_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('admin-password'),
        ));
        $users->save(new User(
            id: 'user_article_editor',
            username: 'article_editor',
            email: 'editor@example.test',
            active: true,
            roleIds: ['role_article_editor'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('editor-password'),
        ));
    }

    private static function assertSecurityHeadersPresent(ResponseInterface $response): void
    {
        self::assertSame(
            AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
            $response->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS,
            $response->getHeaderLine('X-Frame-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_CONTENT_TYPE_OPTIONS,
            $response->getHeaderLine('X-Content-Type-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::REFERRER_POLICY,
            $response->getHeaderLine('Referrer-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL,
            $response->getHeaderLine('Cache-Control'),
        );
    }
}
