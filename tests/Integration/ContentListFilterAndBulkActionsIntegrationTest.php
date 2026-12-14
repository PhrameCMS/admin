<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;

final class ContentListFilterAndBulkActionsIntegrationTest extends TestCase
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

    public function testKeywordSearchAndStateFilterPassExpectedFiltersToEntityListAndPreservePaginationLinks(): void
    {
        [$dogBreedsId] = $this->seedCategoryAndArticleBundles();

        $this->createArticle('Golden Retriever Care Guide', 'published', 'large', $dogBreedsId, true);
        $this->createArticle('Chesapeake Bay Retriever Overview', 'published', 'large', $dogBreedsId, false);
        $this->createArticle('Labrador Retriever Draft', 'draft', 'large', $dogBreedsId, true);
        $this->createArticle('Poodle Grooming Basics', 'published', 'medium', $dogBreedsId, true);

        [$cookie] = $this->login('admin', 'admin-password');

        // 1. Verify exact OperationRequest payload passed to entity.list via spy OperationBus
        $spyRegistry = new OperationRegistry();
        $spyRegistry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.schema', 'Stub schema', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: [
                    'schema' => [
                        'title' => 'Article',
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'title' => 'Title', 'maxLength' => 255],
                        ],
                    ],
                ]);
            }
        });
        $spyListOp = new class implements OperationInterface {
            /** @var list<array<string, mixed>> */
            public array $recordedInputs = [];

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.list', 'Spy list', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->recordedInputs[] = $input;

                return new OperationResult(data: [
                    'items' => [],
                    'total' => 0,
                    'limit' => 20,
                    'offset' => 0,
                ]);
            }
        };
        $spyRegistry->register($spyListOp);

        $responder = $this->kernel->container()->get(AdminResponder::class);
        self::assertInstanceOf(AdminResponder::class, $responder);
        $spyController = new ContentAdminController(
            operationBus: new OperationBus($spyRegistry, new AllowAllPolicyEnforcer(), new JsonSchemaValidator(), new NullAuditLogger()),
            schemaFormMapper: new SchemaFormMapper(),
            responder: $responder,
        );
        $spyReq = $this->psr17
            ->createServerRequest('GET', 'http://localhost/admin/content/content/article?q=Retriever&state=published')
            ->withQueryParams(['q' => 'Retriever', 'state' => 'published'])
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['entity_type' => 'content', 'bundle' => 'article'])
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, new AuthenticatedActor('user_admin', ActorType::Human, roleIds: ['role_admin']));
        $spyResp = $spyController->list($spyReq);
        self::assertSame(200, $spyResp->getStatusCode());
        // 1 primary page query + 3 lightweight count queries for the other workflow states
        self::assertCount(4, $spyListOp->recordedInputs);
        self::assertSame('published', $spyListOp->recordedInputs[0]['state'] ?? null);
        self::assertSame(['title' => ['contains' => 'Retriever']], $spyListOp->recordedInputs[0]['filters'] ?? null);

        // 2. Real end-to-end HTTP request with pagination limit=1
        $page1 = $this->get('/admin/content/content/article?q=Retriever&state=published&limit=1&offset=0', $cookie);
        self::assertSame(200, $page1->getStatusCode());
        self::assertSecurityHeadersPresent($page1);
        $page1Html = (string) $page1->getBody();

        self::assertStringContainsString('Article (2)', $page1Html);
        self::assertStringContainsString('Showing 1–1 of 2', $page1Html);
        self::assertStringContainsString('value="Retriever"', $page1Html);
        self::assertStringContainsString('Retriever', $page1Html);
        self::assertStringNotContainsString('Labrador Retriever Draft', $page1Html);
        self::assertStringNotContainsString('Poodle Grooming Basics', $page1Html);
        self::assertStringContainsString('Clear filters', $page1Html);
        self::assertStringContainsString('href="/admin/content/content/article"', $page1Html);
        // Pagination Next link preserves state=published, q=Retriever, limit=1, offset=1
        self::assertStringContainsString(
            '/admin/content/content/article?state=published&amp;q=Retriever&amp;limit=1&amp;offset=1',
            $page1Html,
        );
        // State tab links preserve q=Retriever and limit=1
        self::assertStringContainsString(
            '/admin/content/content/article?q=Retriever&amp;limit=1',
            $page1Html,
        );
        self::assertStringContainsString(
            '/admin/content/content/article?state=draft&amp;q=Retriever&amp;limit=1',
            $page1Html,
        );

        // Page 2 preserves filters in Previous link
        $page2 = $this->get('/admin/content/content/article?q=Retriever&state=published&limit=1&offset=1', $cookie);
        self::assertSame(200, $page2->getStatusCode());
        $page2Html = (string) $page2->getBody();
        self::assertStringContainsString('Showing 2–2 of 2', $page2Html);
        self::assertStringContainsString(
            '/admin/content/content/article?state=published&amp;q=Retriever&amp;limit=1&amp;offset=0',
            $page2Html,
        );

        // XSS payload in keyword q is strictly escaped
        $xssResp = $this->get('/admin/content/content/article?q=' . rawurlencode('"><script>alert(1)</script>'), $cookie);
        self::assertSame(200, $xssResp->getStatusCode());
        $xssHtml = (string) $xssResp->getBody();
        self::assertStringNotContainsString('<script>alert(1)</script>', $xssHtml);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $xssHtml);
    }

    public function testLabelTemplateBundleKeywordFilterTargetsTemplateField(): void
    {
        $ctx = $this->adminContext();
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'person',
            'label' => 'Person',
            'label_template' => '{first_name} {last_name}',
        ], $ctx));

        foreach (['last_name' => 'Last Name', 'first_name' => 'First Name'] as $name => $label) {
            $this->operationBus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $name,
                'type' => 'string',
                'cardinality' => 1,
            ], $ctx));
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'person',
                'field_name' => $name,
                'label' => $label,
                'required' => true,
            ], $ctx));
        }

        $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'person',
            'fields' => ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'person',
            'fields' => ['first_name' => 'Grace', 'last_name' => 'Hopper'],
        ], $ctx));

        [$cookie] = $this->login('admin', 'admin-password');
        $resp = $this->get('/admin/content/content/person?q=Ada', $cookie);
        self::assertSame(200, $resp->getStatusCode());
        $html = (string) $resp->getBody();

        self::assertStringContainsString('Search First Name', $html);
        self::assertStringContainsString('Ada Lovelace', $html);
        self::assertStringNotContainsString('Grace Hopper', $html);
    }

    public function testEnumEntityReferenceAndBooleanFieldFilteringUnknownKeysAndRbacDegradation(): void
    {
        [$dogBreedsId, $dogCareId] = $this->seedCategoryAndArticleBundles();

        $this->createArticle('Large Breed Guide', 'published', 'large', $dogBreedsId, true);
        $this->createArticle('Small Breed Guide', 'published', 'small', $dogBreedsId, false);
        $this->createArticle('Large Care Routine', 'published', 'large', $dogCareId, false);

        [$cookie] = $this->login('admin', 'admin-password');

        // 1. Filter by entity_reference (?filter[category]=<dogBreedsId>)
        $catResp = $this->get('/admin/content/content/article?filter[category]=' . rawurlencode($dogBreedsId) . '&limit=1', $cookie);
        self::assertSame(200, $catResp->getStatusCode());
        $catHtml = (string) $catResp->getBody();

        self::assertStringContainsString('Article (2)', $catHtml);
        self::assertStringContainsString(sprintf('<option value="%s" selected>Dog Breeds</option>', $dogBreedsId), $catHtml);
        self::assertStringNotContainsString(sprintf('Dog Breeds (%s)', $dogBreedsId), $catHtml);
        self::assertStringContainsString('<option value="large">Large</option>', $catHtml);
        self::assertStringContainsString('<option value="small">Small</option>', $catHtml);
        self::assertStringNotContainsString('Large Care Routine', $catHtml);
        self::assertStringContainsString(
            sprintf('filter%%5Bcategory%%5D=%s&amp;limit=1&amp;offset=1', rawurlencode($dogBreedsId)),
            $catHtml,
        );

        // 2. Filter by enum (?filter[breed_size]=large)
        $enumResp = $this->get('/admin/content/content/article?filter[breed_size]=large', $cookie);
        self::assertSame(200, $enumResp->getStatusCode());
        $enumHtml = (string) $enumResp->getBody();
        self::assertStringContainsString('Article (2)', $enumHtml);
        self::assertStringContainsString('Large Breed Guide', $enumHtml);
        self::assertStringContainsString('Large Care Routine', $enumHtml);
        self::assertStringNotContainsString('Small Breed Guide', $enumHtml);

        // 3. Filter by boolean (?filter[featured]=1 and ?filter[featured]=0)
        $featuredResp = $this->get('/admin/content/content/article?filter[featured]=1', $cookie);
        self::assertSame(200, $featuredResp->getStatusCode());
        $featuredHtml = (string) $featuredResp->getBody();
        self::assertStringContainsString('Article (1)', $featuredHtml);
        self::assertStringContainsString('Large Breed Guide', $featuredHtml);
        self::assertStringNotContainsString('Small Breed Guide', $featuredHtml);

        $notFeaturedResp = $this->get('/admin/content/content/article?filter[featured]=0', $cookie);
        self::assertSame(200, $notFeaturedResp->getStatusCode());
        $notFeaturedHtml = (string) $notFeaturedResp->getBody();
        self::assertStringContainsString('Article (2)', $notFeaturedHtml);
        self::assertStringNotContainsString('Large Breed Guide', $notFeaturedHtml);

        // 4. Combined enum + entity_reference + keyword
        $combinedResp = $this->get(
            '/admin/content/content/article?q=Breed&filter[breed_size]=large&filter[category]=' . rawurlencode($dogBreedsId),
            $cookie,
        );
        self::assertSame(200, $combinedResp->getStatusCode());
        $combinedHtml = (string) $combinedResp->getBody();
        self::assertStringContainsString('Article (1)', $combinedHtml);
        self::assertStringContainsString('Large Breed Guide', $combinedHtml);

        // 5. Unknown / non-filterable / malformed filter[...] keys are ignored cleanly without 500
        $unknownResp = $this->get(
            '/admin/content/content/article?filter[nonexistent]=foo&filter[body]=markdown&filter[tags]=php&filter[breed_size]=invalid_enum',
            $cookie,
        );
        self::assertSame(200, $unknownResp->getStatusCode());
        $unknownHtml = (string) $unknownResp->getBody();
        self::assertStringContainsString('Article (3)', $unknownHtml);

        $scalarFilterResp = $this->get('/admin/content/content/article?filter=not_an_array', $cookie);
        self::assertSame(200, $scalarFilterResp->getStatusCode());
        self::assertStringContainsString('Article (3)', (string) $scalarFilterResp->getBody());

        // 6. RBAC degradation: article_editor lacks taxonomy.category.read -> 200 OK with text input and zero leaked category names
        [$editorCookie] = $this->login('article_editor', 'editor-password');
        $editorResp = $this->get('/admin/content/content/article?filter[category]=' . rawurlencode($dogBreedsId), $editorCookie);
        self::assertSame(200, $editorResp->getStatusCode());
        $editorHtml = (string) $editorResp->getBody();
        self::assertStringContainsString('Article (2)', $editorHtml);
        self::assertMatchesRegularExpression('/<input[^>]*id="content_filter_category"[^>]*type="text"[^>]*name="filter\[category\]"/', $editorHtml);
        self::assertStringNotContainsString('Dog Breeds', $editorHtml);
        self::assertStringNotContainsString('Dog Care', $editorHtml);
    }

    public function testBulkPublishTransitionsThreeDraftsRecordsAuditAsHumanAndSkipsAlreadyInTargetState(): void
    {
        [$dogBreedsId] = $this->seedCategoryAndArticleBundles();

        $draft1 = $this->createArticle('Draft One', 'draft', 'medium', $dogBreedsId, false);
        $draft2 = $this->createArticle('Draft Two', 'draft', 'medium', $dogBreedsId, false);
        $draft3 = $this->createArticle('Draft Three', 'draft', 'medium', $dogBreedsId, false);
        $alreadyPublished = $this->createArticle('Already Live', 'published', 'medium', $dogBreedsId, true);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Bulk publish 3 draft articles preserving active filter return parameters
        $bulkResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'transition:published',
            'ids' => [$draft1, $draft2, $draft3, $draft1], // duplicate ID deduplicated cleanly
            'return_state' => 'draft',
            'return_q' => 'Draft',
            'return_filter' => ['breed_size' => 'medium'],
            'return_limit' => '10',
        ]);
        self::assertSame(302, $bulkResp->getStatusCode());
        $location = $bulkResp->getHeaderLine('Location');
        self::assertStringContainsString('/admin/content/content/article?', $location);
        self::assertStringContainsString('state=draft', $location);
        self::assertStringContainsString('q=Draft', $location);
        self::assertStringContainsString('filter%5Bbreed_size%5D=medium', $location);
        self::assertStringContainsString('limit=10', $location);
        self::assertStringContainsString('status=bulk_transitioned', $location);
        self::assertStringContainsString('bulk_state=published', $location);
        self::assertStringContainsString('bulk_ok=3', $location);
        self::assertStringContainsString('bulk_skipped=0', $location);

        // Following redirect shows summary notice
        $afterResp = $this->get($location, $cookie);
        self::assertSame(200, $afterResp->getStatusCode());
        self::assertSecurityHeadersPresent($afterResp);
        self::assertStringContainsString('Transitioned 3 item(s) to Published.', (string) $afterResp->getBody());

        // Verify all 3 articles are now published
        foreach ([$draft1, $draft2, $draft3] as $id) {
            self::assertSame('published', $this->fetchEntityState($id));
        }

        // Verify audit trail recorded 3 entity.transition entries as human actor user_admin
        $auditRes = $this->operationBus->execute(new OperationRequest(
            operation: 'audit.list',
            input: ['operation' => 'entity.transition', 'limit' => 20],
            context: $this->adminContext(),
        ));
        $records = is_array($auditRes->data['records'] ?? null) ? $auditRes->data['records'] : [];
        $transitionTargets = [];
        foreach ($records as $record) {
            if (is_array($record) && ($record['actor_type'] ?? null) === 'human' && ($record['actor_id'] ?? null) === 'user_admin' && ($record['success'] ?? null) === true) {
                $target = $record['target'] ?? null;
                if (is_string($target)) {
                    $transitionTargets[] = $target;
                }
            }
        }
        self::assertContains($draft1, $transitionTargets);
        self::assertContains($draft2, $transitionTargets);
        self::assertContains($draft3, $transitionTargets);

        // 2. Bulk publish with 1 draft + 1 already published -> skips already-published cleanly
        $draft4 = $this->createArticle('Draft Four', 'draft', 'small', $dogBreedsId, false);
        $skipResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'transition:published',
            'ids' => [$draft4, $alreadyPublished],
        ]);
        self::assertSame(302, $skipResp->getStatusCode());
        $skipListResp = $this->get($skipResp->getHeaderLine('Location'), $cookie);
        self::assertSame(200, $skipListResp->getStatusCode());
        self::assertStringContainsString(
            'Transitioned 1 item(s) to Published (1 already in Published, skipped).',
            (string) $skipListResp->getBody(),
        );

        // 3. Bulk publish when ALL selected items are already published
        $allSkippedResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'transition:published',
            'ids' => [$alreadyPublished],
        ]);
        self::assertSame(302, $allSkippedResp->getStatusCode());
        $allSkippedHtml = (string) $this->get($allSkippedResp->getHeaderLine('Location'), $cookie)->getBody();
        self::assertStringContainsString('All 1 selected item(s) were already in Published (0 changed).', $allSkippedHtml);
    }

    public function testBulkDeleteAndInvalidWorkflowTransitionsHandlePartialAndReferenceFailuresGracefully(): void
    {
        [$dogBreedsId, $dogCareId] = $this->seedCategoryAndArticleBundles();

        // Create an article referencing $dogBreedsId so deleting $dogBreedsId triggers EntityReferencedException
        $article1 = $this->createArticle('Referenced Article', 'draft', 'large', $dogBreedsId, true);
        $article2 = $this->createArticle('Archived Article', 'archived', 'medium', $dogBreedsId, false);
        $article3 = $this->createArticle('Unreferenced Delete Me', 'draft', 'small', null, false);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Bulk delete categories: $dogCareId is unreferenced (deleted), $dogBreedsId is referenced (EntityReferencedException)
        $partialDeleteResp = $this->post('/admin/content/taxonomy/category/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'delete',
            'ids' => [$dogCareId, $dogBreedsId],
        ]);
        self::assertSame(200, $partialDeleteResp->getStatusCode());
        self::assertSecurityHeadersPresent($partialDeleteResp);
        $partialDeleteHtml = (string) $partialDeleteResp->getBody();
        self::assertStringContainsString('Deleted 1 item(s) permanently.', $partialDeleteHtml);
        self::assertStringContainsString('Bulk action reported 1 error(s):', $partialDeleteHtml);
        self::assertStringContainsString('still referenced by 2 entity(ies)', $partialDeleteHtml);

        // Verify $dogCareId was removed and $dogBreedsId still exists
        self::assertSame(404, $this->get("/admin/content/taxonomy/category/{$dogCareId}/edit", $cookie)->getStatusCode());
        self::assertSame(200, $this->get("/admin/content/taxonomy/category/{$dogBreedsId}/edit", $cookie)->getStatusCode());

        // 2. Bulk delete where ONLY referenced entity is selected -> 422 (no 500)
        $onlyRefResp = $this->post('/admin/content/taxonomy/category/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'delete',
            'ids' => [$dogBreedsId],
        ]);
        self::assertSame(422, $onlyRefResp->getStatusCode());
        $onlyRefHtml = (string) $onlyRefResp->getBody();
        self::assertStringNotContainsString('Deleted ', $onlyRefHtml);
        self::assertStringContainsString('still referenced by 2 entity(ies)', $onlyRefHtml);

        // 3. Bulk transition with invalid workflow transition (archived -> published) alongside valid (draft -> published)
        $partialTransResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'transition:published',
            'ids' => [$article1, $article2],
        ]);
        self::assertSame(200, $partialTransResp->getStatusCode());
        $partialTransHtml = (string) $partialTransResp->getBody();
        self::assertStringContainsString('Transitioned 1 item(s) to Published.', $partialTransHtml);
        self::assertStringContainsString('Bulk action reported 1 error(s):', $partialTransHtml);
        self::assertStringContainsString('Archived Article', $partialTransHtml);
        self::assertSame('published', $this->fetchEntityState($article1));
        self::assertSame('archived', $this->fetchEntityState($article2));

        // 4. Clean bulk delete of unreferenced article -> 302 redirect with summary notice
        $cleanDeleteResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'delete',
            'ids' => [$article3],
        ]);
        self::assertSame(302, $cleanDeleteResp->getStatusCode());
        $cleanDeleteHtml = (string) $this->get($cleanDeleteResp->getHeaderLine('Location'), $cookie)->getBody();
        self::assertStringContainsString('Deleted 1 item(s) permanently.', $cleanDeleteHtml);
        self::assertSame(404, $this->get("/admin/content/content/article/{$article3}/edit", $cookie)->getStatusCode());

        // 5. Cross-bundle ID submitted to article bulk endpoint is rejected cleanly without mutating category
        $crossBundleResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'delete',
            'ids' => [$dogBreedsId],
        ]);
        self::assertSame(422, $crossBundleResp->getStatusCode());
        self::assertStringContainsString('does not belong to bundle', (string) $crossBundleResp->getBody());
        self::assertSame(200, $this->get("/admin/content/taxonomy/category/{$dogBreedsId}/edit", $cookie)->getStatusCode());
    }

    public function testBulkCsrfUnauthorizedActorsPartialRbacAndValidationCaps(): void
    {
        [$dogBreedsId] = $this->seedCategoryAndArticleBundles();
        $article1 = $this->createArticle('Protected One', 'draft', 'large', $dogBreedsId, false);
        $article2 = $this->createArticle('Protected Two', 'draft', 'large', $dogBreedsId, false);

        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');
        [$authorCookie, $authorCsrf] = $this->login('draft_author', 'author-password');
        [$viewerCookie, $viewerCsrf] = $this->login('schema_viewer', 'viewer-password');

        // 1. Unauthenticated POST redirects to /admin/login
        $unauthResp = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/content/content/article/bulk')
                ->withParsedBody(['action' => 'transition:published', 'ids' => [$article1]]),
        );
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));

        // 2. Missing / invalid CSRF token returns 403 Forbidden
        self::assertSame(403, $this->post('/admin/content/content/article/bulk', $adminCookie, [
            'action' => 'transition:published',
            'ids' => [$article1],
        ])->getStatusCode());
        self::assertSame(403, $this->post('/admin/content/content/article/bulk', $adminCookie, [
            '_csrf' => 'invalid-csrf-token',
            'action' => 'delete',
            'ids' => [$article1],
        ])->getStatusCode());
        self::assertSame('draft', $this->fetchEntityState($article1));

        // 3. Unauthorized actors (schema_viewer & draft_author) receive 403 Forbidden on bulk publish & bulk delete
        self::assertSame(403, $this->post('/admin/content/content/article/bulk', $viewerCookie, [
            '_csrf' => $viewerCsrf,
            'action' => 'transition:published',
            'ids' => [$article1],
        ])->getStatusCode());

        $authorPublish = $this->post('/admin/content/content/article/bulk', $authorCookie, [
            '_csrf' => $authorCsrf,
            'action' => 'transition:published',
            'ids' => [$article1, $article2],
        ]);
        self::assertSame(403, $authorPublish->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $authorPublish->getBody());

        $authorDelete = $this->post('/admin/content/content/article/bulk', $authorCookie, [
            '_csrf' => $authorCsrf,
            'action' => 'delete',
            'ids' => [$article1],
        ]);
        self::assertSame(403, $authorDelete->getStatusCode());
        self::assertSame('draft', $this->fetchEntityState($article1));

        // 4. Validation errors: invalid action, empty ids, and > MAX_BULK_IDS return 422
        $invalidActionResp = $this->post('/admin/content/content/article/bulk', $adminCookie, [
            '_csrf' => $adminCsrf,
            'action' => 'destroy_everything',
            'ids' => [$article1],
        ]);
        self::assertSame(422, $invalidActionResp->getStatusCode());
        self::assertStringContainsString('Please select a valid bulk action.', (string) $invalidActionResp->getBody());

        $emptyIdsResp = $this->post('/admin/content/content/article/bulk', $adminCookie, [
            '_csrf' => $adminCsrf,
            'action' => 'transition:published',
            'ids' => ['', '   '],
        ]);
        self::assertSame(422, $emptyIdsResp->getStatusCode());
        self::assertStringContainsString('Select at least one content item', (string) $emptyIdsResp->getBody());

        $tooManyIds = [];
        for ($i = 1; $i <= ContentAdminController::MAX_BULK_IDS + 1; $i++) {
            $tooManyIds[] = sprintf('ent_%04d', $i);
        }
        $cappedResp = $this->post('/admin/content/content/article/bulk', $adminCookie, [
            '_csrf' => $adminCsrf,
            'action' => 'delete',
            'ids' => $tooManyIds,
        ]);
        self::assertSame(422, $cappedResp->getStatusCode());
        self::assertStringContainsString('limited to at most 100 items per request', (string) $cappedResp->getBody());

        // 5. Unknown bundle returns 404
        self::assertSame(404, $this->post('/admin/content/content/nonexistent/bulk', $adminCookie, [
            '_csrf' => $adminCsrf,
            'action' => 'delete',
            'ids' => [$article1],
        ])->getStatusCode());

        // 6. Partial per-item RBAC failure: item 1 succeeds, item 2 is denied -> 200 with both summary and denial notice
        $partialPolicy = new class ($article2) implements PolicyEnforcerInterface {
            public function __construct(private readonly string $deniedEntityId) {}

            /**
             * @param list<string> $requiredPermissions
             * @param array<string, mixed> $context
             */
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $input = is_array($context['input'] ?? null) ? $context['input'] : [];
                if ($operation === 'entity.transition' && ($input['id'] ?? null) === $this->deniedEntityId) {
                    throw new AuthorizationException('Denied transition for protected entity.');
                }
            }

            /**
             * @param list<string> $requiredPermissions
             * @param array<string, mixed> $context
             */
            public function isAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): bool {
                return true;
            }
        };

        $partialRegistry = new OperationRegistry();
        $partialRegistry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.schema', 'Stub schema', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: [
                    'schema' => ['title' => 'Article', 'type' => 'object', 'properties' => []],
                ]);
            }
        });
        $partialRegistry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.list', 'Stub list', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: ['items' => [], 'total' => 0, 'limit' => 20, 'offset' => 0]);
            }
        });
        $partialRegistry->register(new class ($article1, $article2) implements OperationInterface {
            public function __construct(private readonly string $id1, private readonly string $id2) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.get', 'Stub get', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $id = is_string($input['id'] ?? null) ? $input['id'] : '';

                return new OperationResult(data: [
                    'entity' => [
                        'id' => $id,
                        'entity_type' => 'content',
                        'bundle' => 'article',
                        'state' => 'draft',
                        'display_label' => $id === $this->id1 ? 'Protected One' : ($id === $this->id2 ? 'Protected Two' : $id),
                        'fields' => [],
                    ],
                ]);
            }
        });
        $partialRegistry->register(new class ($partialPolicy) implements OperationInterface {
            public function __construct(private readonly PolicyEnforcerInterface $policy) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.transition', 'Stub transition', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->policy->assertAllowed($context->actor, 'entity.transition', ['entity.content.article.publish'], ['input' => $input]);

                return new OperationResult(data: ['entity' => ['id' => $input['id'] ?? '']]);
            }
        });

        $responder = $this->kernel->container()->get(AdminResponder::class);
        self::assertInstanceOf(AdminResponder::class, $responder);
        $partialController = new ContentAdminController(
            operationBus: new OperationBus($partialRegistry, $partialPolicy, new JsonSchemaValidator(), new NullAuditLogger()),
            schemaFormMapper: new SchemaFormMapper(),
            responder: $responder,
        );
        $partialReq = $this->psr17
            ->createServerRequest('POST', 'http://localhost/admin/content/content/article/bulk')
            ->withParsedBody(['action' => 'transition:published', 'ids' => [$article1, $article2]])
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['entity_type' => 'content', 'bundle' => 'article'])
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, new AuthenticatedActor('user_admin', ActorType::Human, roleIds: ['role_admin']));
        $partialResp = $partialController->bulk($partialReq);
        self::assertSame(200, $partialResp->getStatusCode());
        $partialHtml = (string) $partialResp->getBody();
        self::assertStringContainsString('Transitioned 1 item(s) to Published.', $partialHtml);
        self::assertStringContainsString('Denied transition for protected entity.', $partialHtml);
    }

    public function testBulkRedirectSkipsEntityReferenceOptionResolutionWhilePreservingAllFilters(): void
    {
        $spyRegistry = new OperationRegistry();
        $spyRegistry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.schema', 'Stub schema', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: [
                    'schema' => [
                        'title' => 'Article',
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'title' => 'Title', 'maxLength' => 255],
                            'breed_size' => ['type' => 'string', 'title' => 'Breed Size', 'enum' => ['small', 'medium', 'large']],
                            'category' => [
                                'type' => 'string',
                                'title' => 'Category',
                                'x-target-entity-type' => 'taxonomy',
                                'x-target-bundles' => ['category'],
                            ],
                            'featured' => ['type' => 'boolean', 'title' => 'Featured'],
                        ],
                    ],
                ]);
            }
        });

        $spyListOp = new class implements OperationInterface {
            /** @var list<array<string, mixed>> */
            private array $recordedInputs = [];

            /**
             * @return list<array<string, mixed>>
             */
            public function consumeRecordedInputs(): array
            {
                $inputs = $this->recordedInputs;
                $this->recordedInputs = [];

                return $inputs;
            }

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.list', 'Spy list', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->recordedInputs[] = $input;

                return new OperationResult(data: [
                    'items' => [],
                    'total' => 0,
                    'limit' => 20,
                    'offset' => 0,
                ]);
            }
        };
        $spyRegistry->register($spyListOp);

        $spyRegistry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.get', 'Stub get', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $id = is_string($input['id'] ?? null) ? $input['id'] : '';

                return new OperationResult(data: [
                    'entity' => [
                        'id' => $id,
                        'entity_type' => 'content',
                        'bundle' => 'article',
                        'state' => 'draft',
                        'display_label' => 'Draft Article',
                        'fields' => ['title' => 'Draft Article'],
                    ],
                ]);
            }
        });

        $spyRegistry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata('entity.transition', 'Stub transition', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: ['entity' => ['id' => $input['id'] ?? '']]);
            }
        });

        $responder = $this->kernel->container()->get(AdminResponder::class);
        self::assertInstanceOf(AdminResponder::class, $responder);

        $spyController = new ContentAdminController(
            operationBus: new OperationBus($spyRegistry, new AllowAllPolicyEnforcer(), new JsonSchemaValidator(), new NullAuditLogger()),
            schemaFormMapper: new SchemaFormMapper(),
            responder: $responder,
        );

        $actor = new AuthenticatedActor('user_admin', ActorType::Human, roleIds: ['role_admin']);

        $bulkReq = $this->psr17
            ->createServerRequest('POST', 'http://localhost/admin/content/content/article/bulk')
            ->withParsedBody([
                'action' => 'transition:published',
                'ids' => ['ent_article_1'],
                'return_state' => 'draft',
                'return_q' => 'Retriever',
                'return_filter' => [
                    'breed_size' => 'large',
                    'category' => 'cat_breeds',
                    'featured' => '1',
                ],
                'return_limit' => '15',
            ])
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['entity_type' => 'content', 'bundle' => 'article'])
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor);

        $bulkResp = $spyController->bulk($bulkReq);

        self::assertSame(302, $bulkResp->getStatusCode());
        $bulkListInputs = $spyListOp->consumeRecordedInputs();
        self::assertSame([], $bulkListInputs);

        $location = $bulkResp->getHeaderLine('Location');
        self::assertSame(
            '/admin/content/content/article?state=draft&q=Retriever&filter%5Bbreed_size%5D=large&filter%5Bcategory%5D=cat_breeds&filter%5Bfeatured%5D=1&limit=15&status=bulk_transitioned&bulk_state=published&bulk_ok=1&bulk_skipped=0',
            $location,
        );

        // Sanity check: list() on the same bundle still resolves taxonomy.category options via entity.list
        $listReq = $this->psr17
            ->createServerRequest('GET', 'http://localhost/admin/content/content/article')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['entity_type' => 'content', 'bundle' => 'article'])
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor);

        $listResp = $spyController->list($listReq);
        self::assertSame(200, $listResp->getStatusCode());
        $listInputs = $spyListOp->consumeRecordedInputs();
        self::assertCount(2, $listInputs);
        self::assertSame('taxonomy', $listInputs[0]['entity_type'] ?? null);
        self::assertSame('category', $listInputs[0]['bundle'] ?? null);
        self::assertSame('content', $listInputs[1]['entity_type'] ?? null);
        self::assertSame('article', $listInputs[1]['bundle'] ?? null);
    }

    public function testStateTabCountsColumnSortingPaginationPerPageSelectorAndUpgradedBulkBar(): void
    {
        [$dogBreedsId] = $this->seedCategoryAndArticleBundles();

        $draftAlpha = $this->createArticle('Alpha Draft Guide', 'draft', 'small', $dogBreedsId, false);
        $this->createArticle('Charlie Review Guide', 'in_review', 'medium', $dogBreedsId, false);
        $this->createArticle('Bravo Published Guide', 'published', 'large', $dogBreedsId, true);
        $this->createArticle('Delta Published Guide', 'published', 'large', $dogBreedsId, true);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. State filter tabs show accurate counts with humanized labels and upgraded bulk action bar
        $allResp = $this->get('/admin/content/content/article', $cookie);
        self::assertSame(200, $allResp->getStatusCode());
        $allHtml = (string) $allResp->getBody();

        self::assertStringContainsString('>All (4)</a>', $allHtml);
        self::assertStringContainsString('>Draft (1)</a>', $allHtml);
        self::assertStringContainsString('>In Review (1)</a>', $allHtml);
        self::assertStringContainsString('>Published (2)</a>', $allHtml);
        self::assertStringContainsString('>Archived (0)</a>', $allHtml);
        self::assertStringContainsString('Page 1 of 1', $allHtml);
        self::assertStringContainsString('name="limit"', $allHtml);
        self::assertStringContainsString('<option value="20" selected>20</option>', $allHtml);
        self::assertStringContainsString('<option value="50">50</option>', $allHtml);
        self::assertStringContainsString('<option value="100">100</option>', $allHtml);

        // Bulk bar live counter badge + humanized Move to options
        self::assertStringContainsString('data-bulk-count="content-bulk-form"', $allHtml);
        self::assertStringContainsString('>0 selected</span>', $allHtml);
        self::assertStringContainsString('data-bulk-submit="content-bulk-form"', $allHtml);
        self::assertStringContainsString('<option value="transition:in_review">Move to: In Review</option>', $allHtml);
        self::assertStringContainsString('<option value="transition:published">Move to: Published</option>', $allHtml);

        // 2. State tab counts respect active field filters (?filter[breed_size]=large -> 2 Published, 0 Draft)
        $filteredResp = $this->get('/admin/content/content/article?filter[breed_size]=large', $cookie);
        self::assertSame(200, $filteredResp->getStatusCode());
        $filteredHtml = (string) $filteredResp->getBody();
        self::assertStringContainsString('>All (2)</a>', $filteredHtml);
        self::assertStringContainsString('>Draft (0)</a>', $filteredHtml);
        self::assertStringContainsString('>In Review (0)</a>', $filteredHtml);
        self::assertStringContainsString('>Published (2)</a>', $filteredHtml);

        // 3. Column sorting by Title ASC and DESC + preservation across pagination, tabs, and per-page selector
        $ascResp = $this->get('/admin/content/content/article?sort=title&dir=asc&limit=2&offset=0', $cookie);
        self::assertSame(200, $ascResp->getStatusCode());
        $ascHtml = (string) $ascResp->getBody();
        self::assertStringContainsString('aria-sort="ascending"', $ascHtml);
        self::assertStringContainsString('Page 1 of 2', $ascHtml);
        $alphaPos = strpos($ascHtml, 'Alpha Draft Guide');
        $bravoPos = strpos($ascHtml, 'Bravo Published Guide');
        self::assertNotFalse($alphaPos);
        self::assertNotFalse($bravoPos);
        self::assertLessThan($bravoPos, $alphaPos);
        self::assertStringNotContainsString('Delta Published Guide', $ascHtml);
        // Next link and state tabs preserve sort=title&dir=asc&limit=2
        self::assertStringContainsString('sort=title&amp;dir=asc&amp;limit=2&amp;offset=2', $ascHtml);
        self::assertStringContainsString('state=draft&amp;sort=title&amp;dir=asc&amp;limit=2', $ascHtml);
        self::assertStringContainsString('<input type="hidden" name="return_sort" value="title">', $ascHtml);
        self::assertStringContainsString('<input type="hidden" name="return_dir" value="asc">', $ascHtml);

        $descResp = $this->get('/admin/content/content/article?sort=title&dir=desc&limit=2&offset=0', $cookie);
        self::assertSame(200, $descResp->getStatusCode());
        $descHtml = (string) $descResp->getBody();
        self::assertStringContainsString('aria-sort="descending"', $descHtml);
        $deltaPos = strpos($descHtml, 'Delta Published Guide');
        $charliePos = strpos($descHtml, 'Charlie Review Guide');
        self::assertNotFalse($deltaPos);
        self::assertNotFalse($charliePos);
        self::assertLessThan($charliePos, $deltaPos);

        // 4. Column sorting by State ASC orders draft -> in_review -> published
        $stateSortResp = $this->get('/admin/content/content/article?sort=state&dir=asc', $cookie);
        self::assertSame(200, $stateSortResp->getStatusCode());
        $stateSortHtml = (string) $stateSortResp->getBody();
        $draftPos = strpos($stateSortHtml, 'Alpha Draft Guide');
        $reviewPos = strpos($stateSortHtml, 'Charlie Review Guide');
        $pubPos = strpos($stateSortHtml, 'Bravo Published Guide');
        self::assertNotFalse($draftPos);
        self::assertNotFalse($reviewPos);
        self::assertNotFalse($pubPos);
        self::assertLessThan($reviewPos, $draftPos);
        self::assertLessThan($pubPos, $reviewPos);

        // 5. Bulk action redirect preserves sort, dir, limit, and humanizes In Review notice
        $bulkResp = $this->post('/admin/content/content/article/bulk', $cookie, [
            '_csrf' => $csrf,
            'action' => 'transition:in_review',
            'ids' => [$draftAlpha],
            'return_sort' => 'title',
            'return_dir' => 'asc',
            'return_limit' => '50',
        ]);
        self::assertSame(302, $bulkResp->getStatusCode());
        $bulkLocation = $bulkResp->getHeaderLine('Location');
        self::assertStringContainsString('sort=title', $bulkLocation);
        self::assertStringContainsString('dir=asc', $bulkLocation);
        self::assertStringContainsString('limit=50', $bulkLocation);

        $afterBulkHtml = (string) $this->get($bulkLocation, $cookie)->getBody();
        self::assertStringContainsString('Transitioned 1 item(s) to In Review.', $afterBulkHtml);
        self::assertStringContainsString('>Draft (0)</a>', $afterBulkHtml);
        self::assertStringContainsString('>In Review (2)</a>', $afterBulkHtml);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function seedCategoryAndArticleBundles(): array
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

        $dogBreedsId = $this->createCategory('Dog Breeds');
        $dogCareId = $this->createCategory('Dog Care');

        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], $ctx));

        $storages = [
            ['name' => 'title', 'type' => 'string', 'cardinality' => 1, 'settings' => []],
            ['name' => 'breed_size', 'type' => 'string', 'cardinality' => 1, 'settings' => ['enum' => ['small', 'medium', 'large']]],
            ['name' => 'category', 'type' => 'entity_reference', 'cardinality' => 1, 'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['category']]],
            ['name' => 'featured', 'type' => 'boolean', 'cardinality' => 1, 'settings' => []],
            ['name' => 'body', 'type' => 'text', 'cardinality' => 1, 'settings' => ['format' => 'markdown']],
            ['name' => 'tags', 'type' => 'string', 'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY, 'settings' => []],
        ];
        foreach ($storages as $storage) {
            $input = [
                'entity_type' => 'content',
                'name' => $storage['name'],
                'type' => $storage['type'],
                'cardinality' => $storage['cardinality'],
            ];
            if ($storage['settings'] !== []) {
                $input['settings'] = $storage['settings'];
            }
            $this->operationBus->execute(new OperationRequest('field_storage.create', $input, $ctx));
        }

        foreach ([
            ['title', 'Title', true],
            ['breed_size', 'Breed Size', false],
            ['category', 'Category', false],
            ['featured', 'Featured', false],
            ['body', 'Body', false],
            ['tags', 'Tags', false],
        ] as [$fieldName, $label, $required]) {
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => $fieldName,
                'label' => $label,
                'required' => $required,
            ], $ctx));
        }

        return [$dogBreedsId, $dogCareId];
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

    private function createArticle(
        string $title,
        string $state,
        ?string $breedSize,
        ?string $categoryId,
        bool $featured,
    ): string {
        $fields = [
            'title' => $title,
            'featured' => $featured,
        ];
        if ($breedSize !== null) {
            $fields['breed_size'] = $breedSize;
        }
        if ($categoryId !== null) {
            $fields['category'] = $categoryId;
        }

        $res = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => $state,
            'fields' => $fields,
        ], $this->adminContext()));
        $entity = $res->data['entity'] ?? null;
        self::assertIsArray($entity);
        $id = $entity['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function fetchEntityState(string $id): string
    {
        $res = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $id], $this->adminContext()));
        $entity = $res->data['entity'] ?? null;
        self::assertIsArray($entity);
        $state = $entity['state'] ?? null;
        self::assertIsString($state);

        return $state;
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
            correlationId: 'test-content-list-bulk',
        );
    }

    private function seedUsersAndRoles(): void
    {
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);

        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_schema_viewer', name: 'schema_viewer', label: 'Schema Viewer', permissions: ['schema.read']));
        $roles->save(new Role(
            id: 'role_draft_author',
            name: 'draft_author',
            label: 'Draft Author',
            permissions: ['schema.read', 'entity.content.article.read', 'entity.content.article.create'],
        ));
        $roles->save(new Role(
            id: 'role_article_editor',
            name: 'article_editor',
            label: 'Article Editor',
            permissions: ['schema.read', 'entity.content.article.read', 'entity.content.article.create', 'entity.content.article.update'],
        ));

        $now = new DateTimeImmutable('2026-11-28T12:00:00Z', new DateTimeZone('UTC'));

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
            id: 'user_schema_viewer',
            username: 'schema_viewer',
            email: 'viewer@example.test',
            active: true,
            roleIds: ['role_schema_viewer'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('viewer-password'),
        ));
        $users->save(new User(
            id: 'user_draft_author',
            username: 'draft_author',
            email: 'author@example.test',
            active: true,
            roleIds: ['role_draft_author'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('author-password'),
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
