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
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;

final class ContentAdminIntegrationTest extends TestCase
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

    public function testEndToEndArticleLifecycleValidationRevisionsWorkflowAndDelete(): void
    {
        $this->seedArticleBundle();
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET /admin/content lists dynamically created bundle with zero hardcoded templates
        $indexResp = $this->get('/admin/content', $cookie);
        self::assertSame(200, $indexResp->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $indexResp->getHeaderLine('Content-Type'));
        self::assertSecurityHeadersPresent($indexResp);
        $indexHtml = (string) $indexResp->getBody();
        self::assertStringContainsString('Article', $indexHtml);
        self::assertStringContainsString('/admin/content/content/article', $indexHtml);
        self::assertStringContainsString('/admin/content/content/article/create', $indexHtml);

        // 2. GET /admin/content/content/article/create renders dynamic form
        $createFormResp = $this->get('/admin/content/content/article/create', $cookie);
        self::assertSame(200, $createFormResp->getStatusCode());
        $createFormHtml = (string) $createFormResp->getBody();
        self::assertStringContainsString('name="fields[title]"', $createFormHtml);
        self::assertStringContainsString('name="fields[slug]"', $createFormHtml);
        self::assertStringContainsString('name="fields[body]"', $createFormHtml);
        self::assertStringContainsString('name="dry_run"', $createFormHtml);

        // 3. POST create with invalid slug -> 422 re-rendered with user values preserved & XSS escaped
        $invalidSlugResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => '<script>alert("xss")</script>',
                'slug' => 'INVALID SLUG!!',
                'body' => 'Draft body text',
            ],
            'log_message' => 'Bad slug attempt',
        ]);
        self::assertSame(422, $invalidSlugResp->getStatusCode());
        self::assertSecurityHeadersPresent($invalidSlugResp);
        $invalidHtml = (string) $invalidSlugResp->getBody();
        self::assertStringContainsString('INVALID SLUG!!', $invalidHtml);
        self::assertStringContainsString('Draft body text', $invalidHtml);
        self::assertStringContainsString('form-error', $invalidHtml);
        self::assertStringContainsString('Must match pattern', $invalidHtml);
        self::assertStringNotContainsString('<script>alert("xss")</script>', $invalidHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $invalidHtml);

        // 4. POST create with dry_run=1 -> 200 diff preview without saving
        $dryRunCreateResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'fields' => [
                'title' => 'Dry Run Preview Title',
                'slug' => 'dry-run-preview',
                'body' => 'Preview body',
            ],
        ]);
        self::assertSame(200, $dryRunCreateResp->getStatusCode());
        $dryRunHtml = (string) $dryRunCreateResp->getBody();
        self::assertStringContainsString('Dry-Run Preview', $dryRunHtml);
        self::assertStringContainsString('No changes saved', $dryRunHtml);
        self::assertStringContainsString('Dry Run Preview Title', $dryRunHtml);

        // Confirm dry-run did NOT persist anything
        $emptyListResp = $this->get('/admin/content/content/article', $cookie);
        self::assertSame(200, $emptyListResp->getStatusCode());
        self::assertStringContainsString('0 items', (string) $emptyListResp->getBody());

        // 5. POST valid create form -> 302 redirect & persists
        $createResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'First Article',
                'slug' => 'first-article',
                'body' => 'Initial body content.',
            ],
            'log_message' => 'Initial human draft',
        ]);
        self::assertSame(302, $createResp->getStatusCode());
        $location = $createResp->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^/admin/content/content/article/(ent_[a-f0-9]+)/edit\?status=created$#', $location);
        if (preg_match('#/article/(ent_[a-f0-9]+)/edit#', $location, $idMatch) !== 1) {
            self::fail('Expected entity ID in redirect Location header.');
        }
        $entityId = $idMatch[1];

        // 6. GET edit form -> pre-populated with current field values & status notice
        $editGetResp = $this->get($location, $cookie);
        self::assertSame(200, $editGetResp->getStatusCode());
        $editHtml = (string) $editGetResp->getBody();
        self::assertStringContainsString('Content item created successfully.', $editHtml);
        self::assertStringContainsString('First Article', $editHtml);
        self::assertStringContainsString('first-article', $editHtml);
        self::assertStringContainsString('Initial body content.', $editHtml);

        // 7. POST edit with dry_run=1 -> 200 diff preview without mutating
        $editDryRunResp = $this->post("/admin/content/content/article/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'fields' => [
                'title' => 'Preview Updated Title',
                'slug' => 'first-article',
                'body' => 'Updated body preview.',
            ],
        ]);
        self::assertSame(200, $editDryRunResp->getStatusCode());
        $editDryRunHtml = (string) $editDryRunResp->getBody();
        self::assertStringContainsString('Dry-Run Preview', $editDryRunHtml);
        self::assertStringContainsString('First Article', $editDryRunHtml);
        self::assertStringContainsString('Preview Updated Title', $editDryRunHtml);

        // 7b. POST edit with invalid slug -> 422 with per-field error and preserved values
        $editInvalidSlug = $this->post("/admin/content/content/article/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Attempted Edit',
                'slug' => 'BAD SLUG',
                'body' => 'Preserved edit body',
            ],
        ]);
        self::assertSame(422, $editInvalidSlug->getStatusCode());
        $editInvalidHtml = (string) $editInvalidSlug->getBody();
        self::assertStringContainsString('BAD SLUG', $editInvalidHtml);
        self::assertStringContainsString('Preserved edit body', $editInvalidHtml);
        self::assertStringContainsString('Must match pattern', $editInvalidHtml);

        // 8. POST edit -> creates revision #2
        $editPostResp = $this->post("/admin/content/content/article/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Updated Article Title',
                'slug' => 'first-article',
                'body' => 'Revised body content.',
            ],
            'log_message' => 'Edited headline and body',
        ]);
        self::assertSame(302, $editPostResp->getStatusCode());
        self::assertSame("/admin/content/content/article/{$entityId}/edit?status=updated", $editPostResp->getHeaderLine('Location'));

        // 9. POST transition draft -> published
        $transitionResp = $this->post("/admin/content/content/article/{$entityId}/transition", $cookie, [
            '_csrf' => $csrf,
            'state' => 'published',
            'log_message' => 'Approved for publication',
        ]);
        self::assertSame(302, $transitionResp->getStatusCode());
        self::assertSame("/admin/content/content/article/{$entityId}/edit?status=transitioned", $transitionResp->getHeaderLine('Location'));

        // 10. GET revisions -> displays all 3 immutable revisions with actor attribution, logMessage, state, and field values
        $revisionsResp = $this->get("/admin/content/content/article/{$entityId}/revisions", $cookie);
        self::assertSame(200, $revisionsResp->getStatusCode());
        self::assertSecurityHeadersPresent($revisionsResp);
        $revisionsHtml = (string) $revisionsResp->getBody();
        self::assertStringContainsString('Revision History (3)', $revisionsHtml);
        self::assertStringContainsString('Revision #3', $revisionsHtml);
        self::assertStringContainsString('Revision #2', $revisionsHtml);
        self::assertStringContainsString('Revision #1', $revisionsHtml);
        self::assertStringContainsString('badge-actor-human', $revisionsHtml);
        self::assertStringContainsString('Human', $revisionsHtml);
        self::assertStringContainsString('user_admin', $revisionsHtml);
        self::assertStringContainsString('Approved for publication', $revisionsHtml);
        self::assertStringContainsString('Edited headline and body', $revisionsHtml);
        self::assertStringContainsString('Initial human draft', $revisionsHtml);
        self::assertStringContainsString('Updated Article Title', $revisionsHtml);
        self::assertStringContainsString('First Article', $revisionsHtml);
        self::assertStringContainsString('badge-published', $revisionsHtml);
        self::assertStringContainsString('badge-draft', $revisionsHtml);

        // 11. POST delete with dry_run=1 -> 200 preview without deleting
        $deleteDryRunResp = $this->post("/admin/content/content/article/{$entityId}/delete", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
        ]);
        self::assertSame(200, $deleteDryRunResp->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Delete', (string) $deleteDryRunResp->getBody());
        self::assertSame(200, $this->get("/admin/content/content/article/{$entityId}/edit", $cookie)->getStatusCode());

        // 12. POST delete -> 302 redirect & entity removed
        $deleteResp = $this->post("/admin/content/content/article/{$entityId}/delete", $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(302, $deleteResp->getStatusCode());
        self::assertSame('/admin/content/content/article?status=deleted', $deleteResp->getHeaderLine('Location'));

        $afterDeleteList = $this->get('/admin/content/content/article?status=deleted&limit=0&offset=-1&state=invalid_state', $cookie);
        self::assertSame(200, $afterDeleteList->getStatusCode());
        self::assertStringContainsString('Content item deleted permanently.', (string) $afterDeleteList->getBody());

        $afterDeleteEdit = $this->get("/admin/content/content/article/{$entityId}/edit", $cookie);
        self::assertSame(404, $afterDeleteEdit->getStatusCode());
    }

    public function testAllNineFieldTypesAndMultiValueCoercionRoundTripAndListFilteringPagination(): void
    {
        $authorId = $this->seedFullNineFieldBundleAndAuthor();
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // Create form renders all 9 field types + multi-value repeater + enum select
        $formResp = $this->get('/admin/content/content/rich_article/create', $cookie);
        self::assertSame(200, $formResp->getStatusCode());
        $formHtml = (string) $formResp->getBody();
        self::assertStringContainsString('name="fields[title]"', $formHtml);
        self::assertStringContainsString('name="fields[body]"', $formHtml);
        self::assertStringContainsString('name="fields[reading_minutes]"', $formHtml);
        self::assertStringContainsString('name="fields[rating]"', $formHtml);
        self::assertStringContainsString('name="fields[featured]"', $formHtml);
        self::assertStringContainsString('name="fields[published_at]"', $formHtml);
        self::assertMatchesRegularExpression('/type="datetime-local"[^>]*name="fields\[published_at\]"[^>]*step="1"/', $formHtml);
        self::assertStringContainsString('name="fields[metadata]"', $formHtml);
        self::assertStringContainsString('name="fields[slug]"', $formHtml);
        self::assertStringContainsString('name="fields[author]"', $formHtml);
        self::assertStringContainsString('name="fields[tags][]"', $formHtml);
        self::assertStringContainsString('data-repeater', $formHtml);
        self::assertStringContainsString('<select', $formHtml);

        // Invalid integer + invalid JSON returns 422 with per-field errors and preserved input
        $coercionErrResp = $this->post('/admin/content/content/rich_article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Coercion Test',
                'slug' => 'coercion-test',
                'reading_minutes' => 'not-an-int',
                'metadata' => '{invalid-json',
            ],
        ]);
        self::assertSame(422, $coercionErrResp->getStatusCode());
        $coercionErrHtml = (string) $coercionErrResp->getBody();
        self::assertStringContainsString('must be a valid integer', $coercionErrHtml);
        self::assertStringContainsString('contains invalid JSON', $coercionErrHtml);
        self::assertStringContainsString('{invalid-json', $coercionErrHtml);

        // Submit valid form with all 9 field types + multi-value tags via form-urlencoded stream body
        $urlencodedBody = http_build_query([
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Complete Nine-Field Post',
                'slug' => 'complete-nine-field-post',
                'category' => 'tutorial',
                'body' => "Line 1\nLine 2",
                'reading_minutes' => '15',
                'rating' => '4.75',
                'featured' => '1',
                'published_at' => '2026-11-24T16:45',
                'metadata' => '{"seo":{"canonical":"https://example.test/post"},"score":10}',
                'author' => $authorId,
                'tags' => ['php', '', 'phramecms', 'twig'],
            ],
        ]);
        $submitReq = $this->psr17
            ->createServerRequest('POST', 'http://localhost/admin/content/content/rich_article/create')
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $cookie])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withHeader('X-CSRF-Token', $csrf)
            ->withBody($this->psr17->createStream($urlencodedBody));
        $submitResp = $this->httpKernel->handle($submitReq);

        self::assertSame(302, $submitResp->getStatusCode());
        if (preg_match('#/rich_article/(ent_[a-f0-9]+)/edit#', $submitResp->getHeaderLine('Location'), $match) !== 1) {
            self::fail('Expected created entity ID in redirect Location header.');
        }
        $createdId = $match[1];

        // Verify persisted typed values via OperationBus entity.get
        $adminCtx = $this->adminContext();
        $stored = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $createdId], $adminCtx));
        $storedEntity = $stored->data['entity'] ?? null;
        self::assertIsArray($storedEntity);
        $storedFields = $storedEntity['fields'] ?? null;
        self::assertIsArray($storedFields);

        self::assertSame('Complete Nine-Field Post', $storedFields['title']);
        self::assertSame('complete-nine-field-post', $storedFields['slug']);
        self::assertSame('tutorial', $storedFields['category']);
        self::assertSame("Line 1\nLine 2", $storedFields['body']);
        self::assertSame(15, $storedFields['reading_minutes']);
        self::assertSame(4.75, $storedFields['rating']);
        self::assertTrue($storedFields['featured']);
        self::assertSame('2026-11-24T16:45:00Z', $storedFields['published_at']);
        self::assertSame(['seo' => ['canonical' => 'https://example.test/post'], 'score' => 10], $storedFields['metadata']);
        self::assertSame($authorId, $storedFields['author']);
        self::assertSame(['php', 'phramecms', 'twig'], $storedFields['tags']);

        // Edit form renders all persisted values including datetime-local, checked checkbox, JSON, and repeater rows
        $editResp = $this->get("/admin/content/content/rich_article/{$createdId}/edit", $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();
        self::assertStringContainsString('2026-11-24T16:45:00', $editHtml);
        self::assertStringContainsString('value="php"', $editHtml);
        self::assertStringContainsString('value="phramecms"', $editHtml);
        self::assertStringContainsString('value="twig"', $editHtml);
        self::assertStringContainsString('checked', $editHtml);

        // Repeater accessibility & plural "+ Add item" copy
        self::assertStringContainsString('id="field_tags_0"', $editHtml);
        self::assertStringContainsString('aria-label="Tags item 2"', $editHtml);
        self::assertStringContainsString('aria-label="Tags item 3"', $editHtml);
        self::assertStringContainsString('aria-label="Remove Tags item 1"', $editHtml);
        self::assertStringContainsString('aria-label="Remove Tags item 2"', $editHtml);
        self::assertStringContainsString('aria-label="Remove Tags item 3"', $editHtml);
        self::assertStringContainsString('aria-label="Tags item"', $editHtml);
        self::assertStringContainsString('aria-label="Remove Tags item"', $editHtml);
        self::assertStringContainsString('aria-label="Add item (Tags)"', $editHtml);
        self::assertStringContainsString('>+ Add item</button>', $editHtml);

        // Primary CTA precedes Validate & Preview Diff and Cancel
        $savePos = strpos($editHtml, 'Save Changes');
        $previewPos = strpos($editHtml, 'Validate &amp; Preview Diff');
        $cancelPos = strpos($editHtml, '>Cancel</a>');
        if ($cancelPos === false) {
            $cancelPos = strpos($editHtml, "Cancel\n");
        }
        self::assertNotFalse($savePos);
        self::assertNotFalse($previewPos);
        self::assertNotFalse($cancelPos);
        self::assertLessThan($previewPos, $savePos);
        self::assertLessThan($cancelPos, $previewPos);

        // Edit clearing optional fields + unchecking boolean checkbox persists updates
        $clearEditResp = $this->post("/admin/content/content/rich_article/{$createdId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Complete Nine-Field Post',
                'slug' => 'complete-nine-field-post',
                'featured' => '0',
                'tags' => [''],
            ],
        ]);
        self::assertSame(302, $clearEditResp->getStatusCode());

        $afterClear = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $createdId], $adminCtx));
        $afterClearEntity = $afterClear->data['entity'] ?? null;
        self::assertIsArray($afterClearEntity);
        $afterClearFields = $afterClearEntity['fields'] ?? null;
        self::assertIsArray($afterClearFields);
        self::assertFalse($afterClearFields['featured']);
        self::assertArrayNotHasKey('tags', $afterClearFields);

        // Create 2 more rich articles in different states for list filter + pagination tests
        $this->post('/admin/content/content/rich_article/create', $cookie, [
            '_csrf' => $csrf,
            'state' => 'published',
            'fields' => ['title' => 'Published Post', 'slug' => 'published-post'],
        ]);
        $this->post('/admin/content/content/rich_article/create', $cookie, [
            '_csrf' => $csrf,
            'state' => 'in_review',
            'fields' => ['title' => 'Review Post', 'slug' => 'review-post'],
        ]);

        // Filter by state=published
        $publishedListResp = $this->get('/admin/content/content/rich_article?state=published', $cookie);
        self::assertSame(200, $publishedListResp->getStatusCode());
        $publishedHtml = (string) $publishedListResp->getBody();
        self::assertStringContainsString('Published Post', $publishedHtml);
        self::assertStringNotContainsString('Review Post', $publishedHtml);
        self::assertStringNotContainsString('Complete Nine-Field Post', $publishedHtml);

        // Pagination limit=1&offset=0 and offset=1
        $page1 = $this->get('/admin/content/content/rich_article?limit=1&offset=0', $cookie);
        self::assertSame(200, $page1->getStatusCode());
        $page1Html = (string) $page1->getBody();
        self::assertStringContainsString('Showing 1–1 of 3', $page1Html);
        self::assertStringContainsString('offset=1', $page1Html);

        $page2 = $this->get('/admin/content/content/rich_article?limit=1&offset=1', $cookie);
        self::assertSame(200, $page2->getStatusCode());
        $page2Html = (string) $page2->getBody();
        self::assertStringContainsString('Showing 2–2 of 3', $page2Html);
        self::assertStringContainsString('offset=0', $page2Html);
        self::assertStringContainsString('offset=2', $page2Html);
    }

    public function testEditSubmitValidatesClearedRequiredFieldsAcrossTypesDryRunAndPreservesValues(): void
    {
        $ctx = $this->adminContext();
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'author', 'label' => 'Author'], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'title', 'type' => 'string', 'cardinality' => 1], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'author',
            'field_name' => 'title',
            'label' => 'Name',
            'required' => true,
        ], $ctx));
        $authorRes = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'author',
            'fields' => ['title' => 'Author One'],
        ], $ctx));
        $authorData = $authorRes->data['entity'] ?? null;
        self::assertIsArray($authorData);
        $authorId = $authorData['id'] ?? null;
        self::assertIsString($authorId);

        $this->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'strict_article', 'label' => 'Strict Article'], $ctx));

        $storages = [
            ['name' => 'body', 'type' => 'text', 'cardinality' => 1, 'settings' => ['format' => 'markdown']],
            ['name' => 'slug', 'type' => 'slug', 'cardinality' => 1, 'settings' => []],
            ['name' => 'author', 'type' => 'entity_reference', 'cardinality' => 1, 'settings' => ['target_entity_type' => 'content', 'target_bundles' => ['author']]],
            ['name' => 'reading_minutes', 'type' => 'integer', 'cardinality' => 1, 'settings' => ['minimum' => 1]],
            ['name' => 'rating', 'type' => 'float', 'cardinality' => 1, 'settings' => ['minimum' => 0.0]],
            ['name' => 'published_at', 'type' => 'datetime', 'cardinality' => 1, 'settings' => []],
            ['name' => 'metadata', 'type' => 'json', 'cardinality' => 1, 'settings' => []],
            ['name' => 'featured', 'type' => 'boolean', 'cardinality' => 1, 'settings' => []],
            ['name' => 'tags', 'type' => 'string', 'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY, 'settings' => []],
            ['name' => 'opt_note', 'type' => 'string', 'cardinality' => 1, 'settings' => []],
            ['name' => 'opt_tags', 'type' => 'string', 'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY, 'settings' => []],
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
            ['body', 'Body', true],
            ['slug', 'Slug', true],
            ['author', 'Author', true],
            ['reading_minutes', 'Reading Minutes', true],
            ['rating', 'Rating', true],
            ['published_at', 'Published At', true],
            ['metadata', 'Metadata', true],
            ['featured', 'Featured', true],
            ['tags', 'Tags', true],
            ['opt_note', 'Optional Note', false],
            ['opt_tags', 'Optional Tags', false],
        ] as [$fieldName, $label, $required]) {
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'strict_article',
                'field_name' => $fieldName,
                'label' => $label,
                'required' => $required,
            ], $ctx));
        }

        $created = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'strict_article',
            'fields' => [
                'title' => 'Initial Title',
                'body' => 'Initial body.',
                'slug' => 'initial-slug',
                'author' => $authorId,
                'reading_minutes' => 12,
                'rating' => 4.5,
                'published_at' => '2026-11-26T10:00:00Z',
                'metadata' => ['k' => 'v'],
                'featured' => true,
                'tags' => ['alpha', 'beta'],
                'opt_note' => 'Keep or clear me',
                'opt_tags' => ['opt-1'],
            ],
        ], $ctx));
        $createdEntity = $created->data['entity'] ?? null;
        self::assertIsArray($createdEntity);
        $entityId = $createdEntity['id'] ?? null;
        self::assertIsString($entityId);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');
        $editPath = "/admin/content/content/strict_article/{$entityId}/edit";

        $validFields = [
            'title' => 'Initial Title',
            'body' => 'Initial body.',
            'slug' => 'initial-slug',
            'author' => $authorId,
            'reading_minutes' => '12',
            'rating' => '4.5',
            'published_at' => '2026-11-26T10:00',
            'metadata' => '{"k":"v"}',
            'featured' => '1',
            'tags' => ['alpha', 'beta'],
            'opt_note' => 'Keep or clear me',
            'opt_tags' => ['opt-1'],
        ];

        // 1. Blank ('') required string & text -> 422, per-field errors, blank preserved, entity unchanged
        $blankStringTextResp = $this->post($editPath, $cookie, [
            '_csrf' => $csrf,
            'fields' => array_merge($validFields, [
                'title' => '',
                'body' => '',
            ]),
        ]);
        self::assertSame(422, $blankStringTextResp->getStatusCode());
        $blankHtml = (string) $blankStringTextResp->getBody();
        self::assertStringContainsString('Field &quot;title&quot; is required.', $blankHtml);
        self::assertStringContainsString('Field &quot;body&quot; is required.', $blankHtml);
        self::assertStringContainsString('name="fields[title]"' . "\n" . '                    value=""', $blankHtml);
        self::assertStringNotContainsString('value="Initial Title"', $blankHtml);
        self::assertStringNotContainsString('Initial body.', $blankHtml);

        // 2. Clearing required slug, entity_reference, integer, float, datetime, json with '' AND '   ' -> 422
        foreach (['', '   '] as $clearedInput) {
            $clearedTypedResp = $this->post($editPath, $cookie, [
                '_csrf' => $csrf,
                'fields' => array_merge($validFields, [
                    'slug' => $clearedInput,
                    'author' => $clearedInput,
                    'reading_minutes' => $clearedInput,
                    'rating' => $clearedInput,
                    'published_at' => $clearedInput,
                    'metadata' => $clearedInput,
                ]),
            ]);
            self::assertSame(422, $clearedTypedResp->getStatusCode());
            $clearedTypedHtml = (string) $clearedTypedResp->getBody();
            self::assertStringContainsString('Field &quot;slug&quot; is required.', $clearedTypedHtml);
            self::assertStringContainsString('Field &quot;author&quot; is required.', $clearedTypedHtml);
            self::assertStringContainsString('Field &quot;reading_minutes&quot; is required.', $clearedTypedHtml);
            self::assertStringContainsString('Field &quot;rating&quot; is required.', $clearedTypedHtml);
            self::assertStringContainsString('Field &quot;published_at&quot; is required.', $clearedTypedHtml);
            self::assertStringContainsString('Field &quot;metadata&quot; is required.', $clearedTypedHtml);
            self::assertStringNotContainsString('value="initial-slug"', $clearedTypedHtml);
            if ($clearedInput === '   ') {
                self::assertStringContainsString('value="   "', $clearedTypedHtml);
            }
        }

        // 3. Removing all items from required multi-value field (omitted or all-blank items) -> 422, empty repeater rendered
        $omittedTagsFields = $validFields;
        unset($omittedTagsFields['tags']);
        foreach ([$omittedTagsFields, array_merge($validFields, ['tags' => ['', '  ']])] as $submittedMultiFields) {
            $clearedMultiResp = $this->post($editPath, $cookie, [
                '_csrf' => $csrf,
                'fields' => $submittedMultiFields,
            ]);
            self::assertSame(422, $clearedMultiResp->getStatusCode());
            $clearedMultiHtml = (string) $clearedMultiResp->getBody();
            self::assertStringContainsString('Field &quot;tags&quot; is required.', $clearedMultiHtml);
            self::assertStringNotContainsString('value="alpha"', $clearedMultiHtml);
            self::assertStringNotContainsString('value="beta"', $clearedMultiHtml);
        }

        // 4. Clearing a required field with dry_run=1 -> 422, no Dry-Run Preview
        $dryRunClearedResp = $this->post($editPath, $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'fields' => array_merge($validFields, [
                'title' => '',
            ]),
        ]);
        self::assertSame(422, $dryRunClearedResp->getStatusCode());
        $dryRunClearedHtml = (string) $dryRunClearedResp->getBody();
        self::assertStringContainsString('Field &quot;title&quot; is required.', $dryRunClearedHtml);
        self::assertStringNotContainsString('Dry-Run Preview', $dryRunClearedHtml);

        // Confirm stored entity remained completely untouched across all 422 failures
        $afterErrors = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $afterErrorsEntity = $afterErrors->data['entity'] ?? null;
        self::assertIsArray($afterErrorsEntity);
        $afterErrorsFields = $afterErrorsEntity['fields'] ?? null;
        self::assertIsArray($afterErrorsFields);
        self::assertSame('Initial Title', $afterErrorsFields['title']);
        self::assertSame('Initial body.', $afterErrorsFields['body']);
        self::assertSame('initial-slug', $afterErrorsFields['slug']);
        self::assertSame(['alpha', 'beta'], $afterErrorsFields['tags']);

        // 5. Regression: clearing optional fields + unchecking required boolean -> 302 and clears stored optionals;
        //    also verifies whitespace-only ('   ') on required string/text still passes through as submitted.
        $optionalClearFields = $validFields;
        unset($optionalClearFields['featured']); // unchecked required boolean checkbox absent from POST
        $optionalClearFields['title'] = '   ';
        $optionalClearFields['body'] = '   ';
        $optionalClearFields['opt_note'] = '';
        $optionalClearFields['opt_tags'] = [''];

        $successResp = $this->post($editPath, $cookie, [
            '_csrf' => $csrf,
            'fields' => $optionalClearFields,
        ]);
        self::assertSame(302, $successResp->getStatusCode());
        self::assertSame($editPath . '?status=updated', $successResp->getHeaderLine('Location'));

        $afterSuccess = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $afterSuccessEntity = $afterSuccess->data['entity'] ?? null;
        self::assertIsArray($afterSuccessEntity);
        $afterSuccessFields = $afterSuccessEntity['fields'] ?? null;
        self::assertIsArray($afterSuccessFields);
        self::assertSame('   ', $afterSuccessFields['title']);
        self::assertSame('   ', $afterSuccessFields['body']);
        self::assertFalse($afterSuccessFields['featured']);
        self::assertArrayNotHasKey('opt_note', $afterSuccessFields);
        self::assertArrayNotHasKey('opt_tags', $afterSuccessFields);
    }

    public function testAiDraftedArticleShowsAgentAttributionAndHumanCanPublishInOneClick(): void
    {
        $this->seedArticleBundle();

        // AI Agent creates a draft article via OperationBus (e.g., via MCP)
        $agentActor = new AuthenticatedActor(
            id: 'agent_content_writer',
            type: ActorType::Agent,
            scopes: ['entity.content.article.create', 'entity.content.article.read'],
            onBehalfOf: 'user_admin',
        );
        $agentResult = $this->operationBus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'state' => 'draft',
                'fields' => [
                    'title' => 'AI Drafted Release Notes',
                    'slug' => 'ai-drafted-release-notes',
                    'body' => 'Generated summary of v0.1.',
                ],
                'log_message' => 'Drafted by AI writing agent',
            ],
            context: new ExecutionContext(actor: $agentActor, correlationId: 'agent-draft-1'),
        ));
        $agentEntity = $agentResult->data['entity'] ?? null;
        self::assertIsArray($agentEntity);
        $articleId = $agentEntity['id'] ?? null;
        self::assertIsString($articleId);

        // Human editor logs in and sees the draft in the draft filter list
        [$cookie, $csrf] = $this->login('admin', 'admin-password');
        $draftListResp = $this->get('/admin/content/content/article?state=draft', $cookie);
        self::assertSame(200, $draftListResp->getStatusCode());
        self::assertStringContainsString('AI Drafted Release Notes', (string) $draftListResp->getBody());

        // Human editor publishes in 1 click from the list view
        $publishResp = $this->post("/admin/content/content/article/{$articleId}/transition", $cookie, [
            '_csrf' => $csrf,
            'state' => 'published',
            'return_to' => 'list',
        ]);
        self::assertSame(302, $publishResp->getStatusCode());
        self::assertSame('/admin/content/content/article?status=transitioned', $publishResp->getHeaderLine('Location'));

        // Revisions view clearly distinguishes AI Agent (revision #1) vs Human (revision #2)
        $revisionsResp = $this->get("/admin/content/content/article/{$articleId}/revisions", $cookie);
        self::assertSame(200, $revisionsResp->getStatusCode());
        $html = (string) $revisionsResp->getBody();

        self::assertStringContainsString('Revision History (2)', $html);
        self::assertStringContainsString('badge-actor-agent', $html);
        self::assertStringContainsString('AI Agent', $html);
        self::assertStringContainsString('agent_content_writer', $html);
        self::assertStringContainsString('Drafted by AI writing agent', $html);
        self::assertStringContainsString('badge-actor-human', $html);
        self::assertStringContainsString('Human', $html);
        self::assertStringContainsString('user_admin', $html);
    }

    public function testRbacAuthorizationCsrfAndCrossBundleGuardsAreStrictlyEnforced(): void
    {
        $this->seedArticleBundle();
        $this->seedPageBundle();

        // Create an article as admin first
        $created = $this->operationBus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'state' => 'draft',
                'fields' => [
                    'title' => 'Protected Article',
                    'slug' => 'protected-article',
                ],
            ],
            context: $this->adminContext(),
        ));
        $entityData = $created->data['entity'] ?? null;
        self::assertIsArray($entityData);
        $articleId = $entityData['id'] ?? null;
        self::assertIsString($articleId);

        // 1. Unauthenticated request redirects to /admin/login
        $unauthResp = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/content'),
        );
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));

        // 2. Role with NO permissions receives 403 on /admin/content
        [$noPermCookie] = $this->login('basic_user', 'basic-password');
        self::assertSame(403, $this->get('/admin/content', $noPermCookie)->getStatusCode());

        // 3. Role with schema.read ONLY receives 403 on list, create submit, and revisions (never bypasses RbacPolicyEnforcer)
        [$schemaViewerCookie, $schemaViewerCsrf] = $this->login('schema_viewer', 'viewer-password');
        self::assertSame(200, $this->get('/admin/content', $schemaViewerCookie)->getStatusCode());
        self::assertSame(403, $this->get('/admin/content/content/article', $schemaViewerCookie)->getStatusCode());
        self::assertSame(403, $this->get("/admin/content/content/article/{$articleId}/revisions", $schemaViewerCookie)->getStatusCode());

        $forbiddenCreate = $this->post('/admin/content/content/article/create', $schemaViewerCookie, [
            '_csrf' => $schemaViewerCsrf,
            'fields' => ['title' => 'Forbidden', 'slug' => 'forbidden'],
        ]);
        self::assertSame(403, $forbiddenCreate->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $forbiddenCreate->getBody());

        // 4. Draft-only author role (schema.read + read + create, NO update/publish/delete) receives 403 on edit/publish/delete
        [$authorCookie, $authorCsrf] = $this->login('draft_author', 'author-password');
        self::assertSame(200, $this->get('/admin/content/content/article', $authorCookie)->getStatusCode());
        self::assertSame(200, $this->get("/admin/content/content/article/{$articleId}/revisions", $authorCookie)->getStatusCode());

        $forbiddenEdit = $this->post("/admin/content/content/article/{$articleId}/edit", $authorCookie, [
            '_csrf' => $authorCsrf,
            'fields' => ['title' => 'Unauthorized Edit', 'slug' => 'protected-article'],
        ]);
        self::assertSame(403, $forbiddenEdit->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $forbiddenEdit->getBody());

        $forbiddenPublish = $this->post("/admin/content/content/article/{$articleId}/transition", $authorCookie, [
            '_csrf' => $authorCsrf,
            'state' => 'published',
        ]);
        self::assertSame(403, $forbiddenPublish->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $forbiddenPublish->getBody());

        $forbiddenDelete = $this->post("/admin/content/content/article/{$articleId}/delete", $authorCookie, [
            '_csrf' => $authorCsrf,
        ]);
        self::assertSame(403, $forbiddenDelete->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $forbiddenDelete->getBody());

        // 5. Missing CSRF token returns 403 on EVERY POST route
        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');
        self::assertSame(403, $this->post('/admin/content/content/article/create', $adminCookie, [
            'fields' => ['title' => 'No CSRF', 'slug' => 'no-csrf'],
        ])->getStatusCode());
        self::assertSame(403, $this->post("/admin/content/content/article/{$articleId}/edit", $adminCookie, [
            'fields' => ['title' => 'No CSRF', 'slug' => 'protected-article'],
        ])->getStatusCode());
        self::assertSame(403, $this->post("/admin/content/content/article/{$articleId}/transition", $adminCookie, [
            'state' => 'published',
        ])->getStatusCode());
        self::assertSame(403, $this->post("/admin/content/content/article/{$articleId}/delete", $adminCookie, [])->getStatusCode());

        // 6. Cross-bundle ID mismatch returns 404 (article ID requested under page bundle)
        self::assertSame(404, $this->get("/admin/content/content/page/{$articleId}/edit", $adminCookie)->getStatusCode());
        self::assertSame(404, $this->get("/admin/content/content/page/{$articleId}/revisions", $adminCookie)->getStatusCode());
        self::assertSame(404, $this->post("/admin/content/content/page/{$articleId}/transition", $adminCookie, [
            '_csrf' => $adminCsrf,
            'state' => 'published',
        ])->getStatusCode());
        self::assertSame(404, $this->post("/admin/content/content/page/{$articleId}/delete", $adminCookie, [
            '_csrf' => $adminCsrf,
        ])->getStatusCode());

        // 7. Unknown bundle returns 404
        self::assertSame(404, $this->get('/admin/content/content/nonexistent', $adminCookie)->getStatusCode());

        // 8. Invalid workflow transition (draft -> draft) returns 422
        $invalidTransition = $this->post("/admin/content/content/article/{$articleId}/transition", $adminCookie, [
            '_csrf' => $adminCsrf,
            'state' => 'draft',
        ]);
        self::assertSame(422, $invalidTransition->getStatusCode());
        self::assertStringContainsString('Validation failed', (string) $invalidTransition->getBody());

        // 9. Dry-run transition returns 200 without mutating state
        $dryTransition = $this->post("/admin/content/content/article/{$articleId}/transition", $adminCookie, [
            '_csrf' => $adminCsrf,
            'state' => 'in_review',
            'dry_run' => '1',
        ]);
        self::assertSame(200, $dryTransition->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Transition to in_review', (string) $dryTransition->getBody());
    }

    public function testControllerRequiresAuthenticatedActorAttribute(): void
    {
        $controller = $this->kernel->container()->get(ContentAdminController::class);
        self::assertInstanceOf(ContentAdminController::class, $controller);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Authenticated actor is required');

        $controller->index($this->psr17->createServerRequest('GET', 'http://localhost/admin/content'));
    }

    public function testSchemaBundleLabelTemplateDrivesContentListDetailRevisionsAndDashboardDisplayLabels(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Create entity type "content" via /admin/schema/entity-types
        $etResp = $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
        ]);
        self::assertSame(302, $etResp->getStatusCode());

        // 2. Dry-run bundle creation with composite label_template "{first_name} {last_name}"
        $dryBundleResp = $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'id' => 'person',
            'label' => 'Person',
            'label_template' => '{first_name} {last_name}',
        ]);
        self::assertSame(200, $dryBundleResp->getStatusCode());
        $dryBundleHtml = (string) $dryBundleResp->getBody();
        self::assertStringContainsString('Dry-Run Preview — Save Bundle', $dryBundleHtml);
        self::assertStringContainsString('{first_name} {last_name}', $dryBundleHtml);
        self::assertStringContainsString('name="label_template"', $dryBundleHtml);

        // 3. Live bundle creation with label_template via /admin/schema/bundles
        $liveBundleResp = $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'person',
            'label' => 'Person',
            'label_template' => '{first_name} {last_name}',
        ]);
        self::assertSame(302, $liveBundleResp->getStatusCode());

        // 4. Attach first_name & last_name fields
        foreach (['first_name' => 'First Name', 'last_name' => 'Last Name'] as $fieldName => $fieldLabel) {
            self::assertSame(302, $this->post('/admin/schema/field-storages', $cookie, [
                '_csrf' => $csrf,
                'entity_type' => 'content',
                'name' => $fieldName,
                'type' => 'string',
                'cardinality' => '1',
            ])->getStatusCode());

            self::assertSame(302, $this->post('/admin/schema/field-instances', $cookie, [
                '_csrf' => $csrf,
                'entity_type' => 'content',
                'bundle' => 'person',
                'field_name' => $fieldName,
                'label' => $fieldLabel,
                'required' => '1',
            ])->getStatusCode());
        }

        // 5. Verify /admin/schema displays configured label_template (both with config.read and with schema.read only)
        $schemaResp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $schemaResp->getStatusCode());
        $schemaHtml = (string) $schemaResp->getBody();
        self::assertStringContainsString('Display Label Template: <code>{first_name} {last_name}</code>', $schemaHtml);
        self::assertStringContainsString('x-phrame-label-template', $schemaHtml);

        [$schemaViewerCookie] = $this->login('schema_viewer', 'viewer-password');
        $viewerSchemaResp = $this->get('/admin/schema', $schemaViewerCookie);
        self::assertSame(200, $viewerSchemaResp->getStatusCode());
        self::assertStringContainsString('Display Label Template: <code>{first_name} {last_name}</code>', (string) $viewerSchemaResp->getBody());

        // 6. Create entity via /admin/content/content/person/create
        $createResp = $this->post('/admin/content/content/person/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
            ],
            'log_message' => 'Created mathematician profile',
        ]);
        self::assertSame(302, $createResp->getStatusCode());
        $location = $createResp->getHeaderLine('Location');
        if (preg_match('#/person/(ent_[a-f0-9]+)/edit#', $location, $match) !== 1) {
            self::fail('Expected created person entity ID in redirect Location header.');
        }
        $personId = $match[1];

        // 7. List view renders composite displayLabel "Ada Lovelace" + resolved Updated By username
        $listResp = $this->get('/admin/content/content/person', $cookie);
        self::assertSame(200, $listResp->getStatusCode());
        $listHtml = (string) $listResp->getBody();
        self::assertStringContainsString('<strong>Ada Lovelace</strong>', $listHtml);
        self::assertStringContainsString('<span title="user_admin">admin</span>', $listHtml);
        self::assertStringNotContainsString('<td><code>user_admin</code></td>', $listHtml);

        // 8. Detail/edit view renders composite displayLabel "Ada Lovelace" in title & topbar breadcrumb
        $editResp = $this->get("/admin/content/content/person/{$personId}/edit", $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        $editHtml = (string) $editResp->getBody();
        self::assertStringContainsString('Edit Person — Ada Lovelace', $editHtml);
        self::assertTopbarBreadcrumbs($editHtml, [
            '<a href="/admin/content">Content</a>',
            '<a href="/admin/content/content/person">Person</a>',
            '<span aria-current="page">Ada Lovelace</span>',
        ]);

        // 9. Register a real agent token and perform an agent update to verify revisions resolve BOTH human and agent labels
        $now = new DateTimeImmutable('2026-11-25T10:00:00Z', new DateTimeZone('UTC'));
        $tokenRepo = $this->kernel->container()->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokenRepo);
        $tokenRepo->save(new AgentToken(
            id: 'tok_bio_agent',
            name: 'bio-enrichment-bot',
            tokenPrefix: 'phm_agent_biob',
            scopes: ['entity.content.person.read', 'entity.content.person.update'],
            onBehalfOf: 'user_admin',
            expiresAt: null,
            revokedAt: null,
            lastUsedAt: null,
            createdAt: $now,
            tokenHash: hash('sha256', 'phm_agent_bio_dummy_secret'),
        ));

        $bioAgent = new AuthenticatedActor(
            id: 'tok_bio_agent',
            type: ActorType::Agent,
            scopes: ['entity.content.person.read', 'entity.content.person.update'],
            onBehalfOf: 'user_admin',
            displayName: 'bio-enrichment-bot',
        );
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [
                'id' => $personId,
                'fields' => [
                    'first_name' => 'Ada',
                    'last_name' => 'Lovelace',
                ],
                'log_message' => 'Verified biography metadata',
            ],
            context: new ExecutionContext(actor: $bioAgent, correlationId: 'bio-update-1'),
        ));

        // Revisions page displays "Ada Lovelace" + resolved human username & agent token name + topbar breadcrumbs
        $revisionsResp = $this->get("/admin/content/content/person/{$personId}/revisions", $cookie);
        self::assertSame(200, $revisionsResp->getStatusCode());
        $revisionsHtml = (string) $revisionsResp->getBody();
        self::assertStringContainsString('Revisions — Ada Lovelace', $revisionsHtml);
        self::assertTopbarBreadcrumbs($revisionsHtml, [
            '<a href="/admin/content">Content</a>',
            '<a href="/admin/content/content/person">Person</a>',
            sprintf('<a href="/admin/content/content/person/%s/edit">Ada Lovelace</a>', $personId),
            '<span aria-current="page">Revisions</span>',
        ]);
        self::assertStringContainsString('<span title="user_admin">admin</span>', $revisionsHtml);
        self::assertStringContainsString('<span title="tok_bio_agent">bio-enrichment-bot</span>', $revisionsHtml);
        self::assertStringNotContainsString('<code>user_admin</code>', $revisionsHtml);
        self::assertStringNotContainsString('<code>tok_bio_agent</code>', $revisionsHtml);

        // 10. Dashboard editorial queue also renders composite displayLabel "Ada Lovelace"
        $dashResp = $this->get('/admin', $cookie);
        self::assertSame(200, $dashResp->getStatusCode());
        self::assertStringContainsString('Ada Lovelace', (string) $dashResp->getBody());
    }

    /**
     * @param list<string> $expectedFragments
     */
    private static function assertTopbarBreadcrumbs(string $html, array $expectedFragments): void
    {
        if (preg_match('/<header class="admin-topbar">.*?<\/header>/s', $html, $topbar) !== 1) {
            self::fail('Expected <header class="admin-topbar"> in rendered HTML.');
        }

        if (preg_match('/<main id="admin-main" class="admin-main">.*?<\/main>/s', $html, $main) !== 1) {
            self::fail('Expected <main id="admin-main" class="admin-main"> in rendered HTML.');
        }

        self::assertStringContainsString('aria-label="Breadcrumb"', $topbar[0]);
        foreach ($expectedFragments as $fragment) {
            self::assertStringContainsString($fragment, $topbar[0]);
        }
        self::assertStringNotContainsString('class="breadcrumbs"', $main[0]);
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
            correlationId: 'test-seed',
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
        $roles->save(new Role(id: 'role_basic', name: 'basic', label: 'Basic', permissions: []));

        $now = new DateTimeImmutable('2026-11-24T12:00:00Z', new DateTimeZone('UTC'));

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
            id: 'user_basic',
            username: 'basic_user',
            email: 'basic@example.test',
            active: true,
            roleIds: ['role_basic'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('basic-password'),
        ));
    }

    private function seedArticleBundle(): void
    {
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('entity_type.create', [
            'id' => 'content',
            'label' => 'Content',
        ], $ctx));

        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
            'description' => 'Editorial articles.',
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
            'name' => 'slug',
            'type' => 'slug',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'slug',
            'label' => 'Slug',
            'required' => true,
        ], $ctx));

        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'body',
            'type' => 'text',
            'cardinality' => 1,
            'settings' => ['format' => 'markdown'],
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'body',
            'label' => 'Body',
        ], $ctx));
    }

    private function seedPageBundle(): void
    {
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'page',
            'label' => 'Page',
        ], $ctx));

        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'page',
            'field_name' => 'title',
            'label' => 'Title',
            'required' => true,
        ], $ctx));
    }

    private function seedFullNineFieldBundleAndAuthor(): string
    {
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('entity_type.create', [
            'id' => 'content',
            'label' => 'Content',
        ], $ctx));

        // Author bundle for entity_reference target
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'author',
            'label' => 'Author',
        ], $ctx));

        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'author',
            'field_name' => 'title',
            'label' => 'Name',
            'required' => true,
        ], $ctx));

        $authorRes = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'author',
            'fields' => ['title' => 'Jane Doe'],
        ], $ctx));
        $authorData = $authorRes->data['entity'] ?? null;
        self::assertIsArray($authorData);
        $authorId = $authorData['id'] ?? null;
        self::assertIsString($authorId);

        // Rich article bundle with all 9 built-in field types + multi-value tags
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'rich_article',
            'label' => 'Rich Article',
        ], $ctx));

        $storages = [
            ['name' => 'slug', 'type' => 'slug', 'cardinality' => 1, 'settings' => []],
            ['name' => 'category', 'type' => 'string', 'cardinality' => 1, 'settings' => ['enum' => ['news', 'tutorial', 'release']]],
            ['name' => 'body', 'type' => 'text', 'cardinality' => 1, 'settings' => ['format' => 'markdown']],
            ['name' => 'reading_minutes', 'type' => 'integer', 'cardinality' => 1, 'settings' => ['minimum' => 1, 'maximum' => 120]],
            ['name' => 'rating', 'type' => 'float', 'cardinality' => 1, 'settings' => ['minimum' => 0.5, 'maximum' => 5.0]],
            ['name' => 'featured', 'type' => 'boolean', 'cardinality' => 1, 'settings' => []],
            ['name' => 'published_at', 'type' => 'datetime', 'cardinality' => 1, 'settings' => []],
            ['name' => 'metadata', 'type' => 'json', 'cardinality' => 1, 'settings' => []],
            ['name' => 'author', 'type' => 'entity_reference', 'cardinality' => 1, 'settings' => ['target_entity_type' => 'content', 'target_bundles' => ['author']]],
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

        $instances = [
            ['field_name' => 'title', 'label' => 'Title', 'required' => true],
            ['field_name' => 'slug', 'label' => 'Slug', 'required' => true],
            ['field_name' => 'category', 'label' => 'Category', 'required' => false],
            ['field_name' => 'body', 'label' => 'Body', 'required' => false],
            ['field_name' => 'reading_minutes', 'label' => 'Reading Minutes', 'required' => false],
            ['field_name' => 'rating', 'label' => 'Rating', 'required' => false],
            ['field_name' => 'featured', 'label' => 'Featured', 'required' => false],
            ['field_name' => 'published_at', 'label' => 'Published At', 'required' => false],
            ['field_name' => 'metadata', 'label' => 'Metadata', 'required' => false],
            ['field_name' => 'author', 'label' => 'Author', 'required' => false],
            ['field_name' => 'tags', 'label' => 'Tags', 'required' => false],
        ];

        foreach ($instances as $instance) {
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'rich_article',
                'field_name' => $instance['field_name'],
                'label' => $instance['label'],
                'required' => $instance['required'],
            ], $ctx));
        }

        return $authorId;
    }

    public function testMarkdownToolbarAutoSlugBindingStrictCspAndSafeAdminJs(): void
    {
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('entity_type.create', [
            'id' => 'content',
            'label' => 'Content',
        ], $ctx));

        // 1. Standard bundle with title, slug, markdown body, and plain summary
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'blog_post',
            'label' => 'Blog Post',
        ], $ctx));

        // 2. Templated bundle using x-phrame-label-template with custom primary field `headline`
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'press_release',
            'label' => 'Press Release',
            'label_template' => '{headline}',
        ], $ctx));

        foreach ([
            ['name' => 'title', 'type' => 'string', 'settings' => []],
            ['name' => 'headline', 'type' => 'string', 'settings' => []],
            ['name' => 'slug', 'type' => 'slug', 'settings' => []],
            ['name' => 'body', 'type' => 'text', 'settings' => ['format' => 'markdown']],
            ['name' => 'summary', 'type' => 'text', 'settings' => ['format' => 'plain']],
        ] as $storage) {
            $input = [
                'entity_type' => 'content',
                'name' => $storage['name'],
                'type' => $storage['type'],
                'cardinality' => 1,
            ];
            if ($storage['settings'] !== []) {
                $input['settings'] = $storage['settings'];
            }
            $this->operationBus->execute(new OperationRequest('field_storage.create', $input, $ctx));
        }

        foreach ([
            ['bundle' => 'blog_post', 'field_name' => 'title', 'label' => 'Title', 'required' => true],
            ['bundle' => 'blog_post', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true],
            ['bundle' => 'blog_post', 'field_name' => 'body', 'label' => 'Body', 'required' => false],
            ['bundle' => 'blog_post', 'field_name' => 'summary', 'label' => 'Summary', 'required' => false],
            ['bundle' => 'press_release', 'field_name' => 'headline', 'label' => 'Headline', 'required' => true],
            ['bundle' => 'press_release', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true],
        ] as $instance) {
            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => $instance['bundle'],
                'field_name' => $instance['field_name'],
                'label' => $instance['label'],
                'required' => $instance['required'],
            ], $ctx));
        }

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // A. Create form renders Markdown editor controls for `body`, plain textarea for `summary`,
        //    and auto-slug target binding for `slug` -> `field_title`.
        $createResp = $this->get('/admin/content/content/blog_post/create', $cookie);
        self::assertSame(200, $createResp->getStatusCode());
        self::assertSecurityHeadersPresent($createResp);
        $createHtml = (string) $createResp->getBody();

        self::assertMatchesRegularExpression(
            '/<div class="form-field" data-field-name="body" data-field-type="text">.*?data-markdown-editor.*?data-markdown-toolbar.*?data-md-action="bold".*?data-md-action="italic".*?data-md-action="heading".*?data-md-action="link".*?data-md-action="code".*?data-md-action="list".*?data-md-mode="write".*?data-md-mode="preview".*?data-markdown-input.*?data-markdown-preview/s',
            $createHtml,
        );

        // Plain text field `summary` MUST NOT render Markdown editor wrapper or toolbar controls
        if (preg_match('/<div class="form-field" data-field-name="summary" data-field-type="text">(.*?)<\/div>\s*(?:<div class="form-field"|<\/form>|<div class="form-actions"|<div class="form-field">)/s', $createHtml, $summaryMatch) !== 1) {
            self::fail('Expected plain text summary field wrapper in rendered HTML.');
        }
        self::assertStringContainsString('<textarea', $summaryMatch[1]);
        self::assertStringContainsString('name="fields[summary]"', $summaryMatch[1]);
        self::assertStringNotContainsString('data-markdown-editor', $summaryMatch[1]);
        self::assertStringNotContainsString('data-markdown-toolbar', $summaryMatch[1]);

        // Slug field binds to field_title on create form
        self::assertMatchesRegularExpression(
            '/<input[^>]*id="field_slug"[^>]*data-slug-target[^>]*data-slug-source="field_title"[^>]*>/s',
            $createHtml,
        );

        // Strict CSP HTML guarantees: zero inline <script> blocks and zero inline event handlers
        self::assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $createHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $createHtml);

        // B. Templated bundle create form binds slug source to `field_headline` from x-phrame-label-template
        $pressCreateResp = $this->get('/admin/content/content/press_release/create', $cookie);
        self::assertSame(200, $pressCreateResp->getStatusCode());
        self::assertSecurityHeadersPresent($pressCreateResp);
        $pressHtml = (string) $pressCreateResp->getBody();
        self::assertMatchesRegularExpression(
            '/<input[^>]*id="field_slug"[^>]*data-slug-target[^>]*data-slug-source="field_headline"[^>]*>/s',
            $pressHtml,
        );
        self::assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $pressHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $pressHtml);

        // C. Edit form with already-populated slug MUST NOT attach auto-slug attributes,
        //    while still rendering the Markdown toolbar for `body`.
        $postCreate = $this->post('/admin/content/content/blog_post/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Hello Markdown',
                'slug' => 'hello-markdown',
                'body' => "# Heading\n\n**Bold** text",
                'summary' => 'Plain summary.',
            ],
        ]);
        self::assertSame(302, $postCreate->getStatusCode());
        $editLocation = $postCreate->getHeaderLine('Location');

        $editResp = $this->get($editLocation, $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        self::assertSecurityHeadersPresent($editResp);
        $editHtml = (string) $editResp->getBody();

        self::assertStringContainsString('data-markdown-editor', $editHtml);
        self::assertStringNotContainsString('data-slug-target', $editHtml);
        self::assertStringNotContainsString('data-slug-source=', $editHtml);
        self::assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $editHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $editHtml);

        // D. /admin/assets/admin.js and /admin/assets/ext/form/form.js serve 200 OK with zero unsafe HTML sinks
        $jsResp = $this->get('/admin/assets/admin.js', $cookie);
        self::assertSame(200, $jsResp->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $jsResp->getHeaderLine('Content-Type'));
        $jsBody = (string) $jsResp->getBody();
        self::assertStringContainsString('data-markdown-editor', $jsBody);
        self::assertStringNotContainsString('innerHTML', $jsBody);
        self::assertStringNotContainsString('outerHTML', $jsBody);
        self::assertStringNotContainsString('insertAdjacentHTML', $jsBody);
        self::assertStringNotContainsString('document.write', $jsBody);

        $formJsResp = $this->get('/admin/assets/ext/form/form.js', $cookie);
        self::assertSame(200, $formJsResp->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $formJsResp->getHeaderLine('Content-Type'));
        $formJsBody = (string) $formJsResp->getBody();
        self::assertStringContainsString('data-slug-target', $formJsBody);
        self::assertStringNotContainsString('innerHTML', $formJsBody);
        self::assertStringNotContainsString('outerHTML', $formJsBody);
        self::assertStringNotContainsString('insertAdjacentHTML', $formJsBody);
        self::assertStringNotContainsString('document.write', $formJsBody);
    }

    public function testUrlEmailAndColorHtml5InputsOptionalColorClearingAndCspSafetyEndToEnd(): void
    {
        $ctx = $this->adminContext();
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'brand_profile',
            'label' => 'Brand Profile',
        ], $ctx));

        $fields = [
            ['name' => 'title', 'type' => 'string', 'cardinality' => 1, 'label' => 'Brand Name', 'required' => true, 'settings' => [], 'constraints' => []],
            ['name' => 'website', 'type' => 'url', 'cardinality' => 1, 'label' => 'Website', 'required' => true, 'settings' => ['maxLength' => 200], 'constraints' => ['minLength' => 10]],
            ['name' => 'contact_email', 'type' => 'email', 'cardinality' => 1, 'label' => 'Contact Email', 'required' => false, 'settings' => ['maxLength' => 120], 'constraints' => ['minLength' => 5]],
            ['name' => 'brand_color', 'type' => 'color', 'cardinality' => 1, 'label' => 'Brand Color', 'required' => true, 'settings' => [], 'constraints' => []],
            ['name' => 'accent_color', 'type' => 'color', 'cardinality' => 1, 'label' => 'Accent Color', 'required' => false, 'settings' => [], 'constraints' => []],
            ['name' => 'social_links', 'type' => 'url', 'cardinality' => -1, 'label' => 'Social Links', 'required' => false, 'settings' => [], 'constraints' => []],
            ['name' => 'team_emails', 'type' => 'email', 'cardinality' => -1, 'label' => 'Team Emails', 'required' => false, 'settings' => [], 'constraints' => []],
            ['name' => 'palette', 'type' => 'color', 'cardinality' => -1, 'label' => 'Palette', 'required' => false, 'settings' => [], 'constraints' => []],
        ];

        foreach ($fields as $field) {
            $storageInput = [
                'entity_type' => 'content',
                'name' => $field['name'],
                'type' => $field['type'],
                'cardinality' => $field['cardinality'],
            ];
            if ($field['settings'] !== []) {
                $storageInput['settings'] = $field['settings'];
            }
            $this->operationBus->execute(new OperationRequest('field_storage.create', $storageInput, $ctx));

            $instanceInput = [
                'entity_type' => 'content',
                'bundle' => 'brand_profile',
                'field_name' => $field['name'],
                'label' => $field['label'],
                'required' => $field['required'],
            ];
            if ($field['constraints'] !== []) {
                $instanceInput['constraints'] = $field['constraints'];
            }
            $this->operationBus->execute(new OperationRequest('field_instance.attach', $instanceInput, $ctx));
        }

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET create form renders HTML5 url, email, and color controls with length constraints, optional color toggle, and CSP-safe markup
        $createResp = $this->get('/admin/content/content/brand_profile/create', $cookie);
        self::assertSame(200, $createResp->getStatusCode());
        self::assertSecurityHeadersPresent($createResp);
        $createHtml = (string) $createResp->getBody();

        self::assertMatchesRegularExpression(
            '/<input[^>]*id="field_website"[^>]*type="url"[^>]*name="fields\[website\]"[^>]*required[^>]*minlength="10"[^>]*maxlength="200"/s',
            $createHtml,
        );
        self::assertMatchesRegularExpression(
            '/<input[^>]*id="field_contact_email"[^>]*type="email"[^>]*name="fields\[contact_email\]"[^>]*minlength="5"[^>]*maxlength="120"/s',
            $createHtml,
        );
        self::assertMatchesRegularExpression(
            '/<div class="color-field" data-color-field="required">.*?<input[^>]*id="field_brand_color"[^>]*type="color"[^>]*name="fields\[brand_color\]"[^>]*value="#000000"[^>]*required/s',
            $createHtml,
        );
        self::assertMatchesRegularExpression(
            '/<div class="color-field" data-color-field="required">(?:(?!<\/div>).)*?<input[^>]*data-color-hex[^>]*\bhidden\b[^>]*\bdisabled\b[^>]*>/s',
            $createHtml,
        );
        self::assertMatchesRegularExpression(
            '/<div class="color-field" data-color-field="optional">.*?<input type="hidden" name="fields\[accent_color\]\[enabled\]" value="0">.*?<input[^>]*id="field_accent_color_enabled"[^>]*type="checkbox"[^>]*name="fields\[accent_color\]\[enabled\]"[^>]*value="1"[^>]*>.*?<input[^>]*id="field_accent_color"[^>]*type="color"[^>]*name="fields\[accent_color\]\[value\]"[^>]*value="#000000"/s',
            $createHtml,
        );
        self::assertMatchesRegularExpression(
            '/<div class="color-field" data-color-field="optional">(?:(?!<\/div>).)*?<input[^>]*data-color-hex[^>]*\bhidden\b[^>]*\bdisabled\b[^>]*>/s',
            $createHtml,
        );
        // Optional accent_color checkbox starts unchecked
        self::assertDoesNotMatchRegularExpression(
            '/<input[^>]*id="field_accent_color_enabled"[^>]*\bchecked\b/s',
            $createHtml,
        );
        // Multi-value url, email, and color repeaters
        self::assertMatchesRegularExpression('/type="url"[^>]*name="fields\[social_links\]\[\]"/', $createHtml);
        self::assertMatchesRegularExpression('/type="email"[^>]*name="fields\[team_emails\]\[\]"/', $createHtml);
        self::assertMatchesRegularExpression(
            '/<div class="color-field color-field-multi" data-color-field="multi">.*?type="color"[^>]*data-color-picker[^>]*hidden.*?type="text"[^>]*name="fields\[palette\]\[\]"/s',
            $createHtml,
        );
        self::assertMatchesRegularExpression(
            '/<div class="color-field color-field-multi" data-color-field="multi">(?:(?!<\/div>).)*?<input(?![^>]*\bdisabled\b)(?![^>]*\bhidden\b)[^>]*type="text"[^>]*name="fields\[palette\]\[\]"[^>]*data-color-hex[^>]*>/s',
            $createHtml,
        );
        // Strict CSP: zero inline scripts or inline on* handlers
        self::assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $createHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $createHtml);

        // 2. POST create simulating a browser submitting untouched optional color (enabled=0, value=#000000) without JS
        $postCreate = $this->post('/admin/content/content/brand_profile/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Acme Corp',
                'website' => 'https://acme.example.com',
                'contact_email' => 'hello@acme.example.com',
                'brand_color' => '#2563EB',
                'accent_color' => ['enabled' => '0', 'value' => '#000000'],
                'social_links' => ['https://social.acme.example', ''],
                'team_emails' => ['ops@acme.example.com', '   '],
                'palette' => ['#112233', '', '#AABBCC'],
            ],
        ]);
        self::assertSame(302, $postCreate->getStatusCode());
        $editLocation = $postCreate->getHeaderLine('Location');
        if (preg_match('#/brand_profile/(ent_[a-f0-9]+)/edit#', $editLocation, $idMatch) !== 1) {
            self::fail('Expected entity ID in redirect Location header, got: ' . $editLocation);
        }
        $entityId = $idMatch[1];

        $storedResult = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $storedEntity = $storedResult->data['entity'] ?? null;
        self::assertIsArray($storedEntity);
        $storedFields = $storedEntity['fields'] ?? null;
        self::assertIsArray($storedFields);

        self::assertSame('https://acme.example.com', $storedFields['website']);
        self::assertSame('hello@acme.example.com', $storedFields['contact_email']);
        self::assertSame('#2563eb', $storedFields['brand_color']);
        // Optional accent_color MUST NOT have been silently set to #000000
        self::assertNull($storedFields['accent_color'] ?? null);
        self::assertSame(['https://social.acme.example'], $storedFields['social_links']);
        self::assertSame(['ops@acme.example.com'], $storedFields['team_emails']);
        self::assertSame(['#112233', '#aabbcc'], $storedFields['palette']);

        // 3. GET edit form preserves unset optional color (checkbox unchecked) and populates stored values
        $editGetResp = $this->get("/admin/content/content/brand_profile/{$entityId}/edit", $cookie);
        self::assertSame(200, $editGetResp->getStatusCode());
        $editHtml = (string) $editGetResp->getBody();
        self::assertStringContainsString('value="https://acme.example.com"', $editHtml);
        self::assertStringContainsString('value="hello@acme.example.com"', $editHtml);
        self::assertMatchesRegularExpression('/id="field_brand_color"[^>]*value="#2563eb"/s', $editHtml);
        self::assertDoesNotMatchRegularExpression('/<input[^>]*id="field_accent_color_enabled"[^>]*\bchecked\b/s', $editHtml);

        // 4. POST edit enabling optional color -> persists normalized lowercase hex
        $enableColorResp = $this->post("/admin/content/content/brand_profile/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Acme Corp',
                'website' => 'https://acme.example.com',
                'contact_email' => 'hello@acme.example.com',
                'brand_color' => '#2563eb',
                'accent_color' => ['enabled' => '1', 'value' => '#AA11BB'],
                'social_links' => ['https://social.acme.example'],
                'team_emails' => ['ops@acme.example.com'],
                'palette' => ['#112233', '#aabbcc'],
            ],
        ]);
        self::assertSame(302, $enableColorResp->getStatusCode());

        $afterEnable = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $enabledEntity = $afterEnable->data['entity'] ?? null;
        self::assertIsArray($enabledEntity);
        self::assertIsArray($enabledEntity['fields'] ?? null);
        self::assertSame('#aa11bb', $enabledEntity['fields']['accent_color']);

        // GET edit now renders accent_color checkbox checked and value="#aa11bb"
        $editWithColorHtml = (string) $this->get("/admin/content/content/brand_profile/{$entityId}/edit", $cookie)->getBody();
        self::assertMatchesRegularExpression('/<input[^>]*id="field_accent_color_enabled"[^>]*\bchecked\b/s', $editWithColorHtml);
        self::assertMatchesRegularExpression('/id="field_accent_color"[^>]*type="color"[^>]*value="#aa11bb"/s', $editWithColorHtml);

        // 5. POST edit unchecking optional color -> clears accent_color back to null (NOT #000000)
        $clearColorResp = $this->post("/admin/content/content/brand_profile/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Acme Corp',
                'website' => 'https://acme.example.com',
                'contact_email' => '',
                'brand_color' => '#2563eb',
                'accent_color' => ['enabled' => '0', 'value' => '#aa11bb'],
                'social_links' => [''],
                'team_emails' => [''],
                'palette' => [''],
            ],
        ]);
        self::assertSame(302, $clearColorResp->getStatusCode());

        $afterClear = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $clearedEntity = $afterClear->data['entity'] ?? null;
        self::assertIsArray($clearedEntity);
        self::assertIsArray($clearedEntity['fields'] ?? null);
        self::assertNull($clearedEntity['fields']['accent_color'] ?? null);
        self::assertNull($clearedEntity['fields']['contact_email'] ?? null);

        // 6. POST invalid url (with XSS quote breakout attempt), invalid email, and invalid color -> 422 with escaped output & zero XSS
        $invalidResp = $this->post('/admin/content/content/brand_profile/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Bad Brand',
                'website' => 'javascript:alert("xss")',
                'contact_email' => '" onclick="alert(1)',
                'brand_color' => 'not-a-color',
                'accent_color' => ['enabled' => '0', 'value' => '#000000'],
            ],
        ]);
        self::assertSame(422, $invalidResp->getStatusCode());
        self::assertSecurityHeadersPresent($invalidResp);
        $invalidHtml = (string) $invalidResp->getBody();

        self::assertStringContainsString('form-error', $invalidHtml);
        self::assertStringContainsString('value="&quot; onclick=&quot;alert(1)"', $invalidHtml);
        self::assertStringNotContainsString('" onclick="alert(1)', $invalidHtml);
        self::assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $invalidHtml);
        // Untouched optional accent_color remains unchecked after 422 re-render
        self::assertDoesNotMatchRegularExpression('/<input[^>]*id="field_accent_color_enabled"[^>]*\bchecked\b/s', $invalidHtml);
        // Hidden companion hex inputs stay disabled on 422 re-render so non-focusable inputs never block no-JS submission
        self::assertMatchesRegularExpression(
            '/<div class="color-field" data-color-field="required">(?:(?!<\/div>).)*?<input[^>]*value="not-a-color"[^>]*data-color-hex[^>]*\bhidden\b[^>]*\bdisabled\b[^>]*>/s',
            $invalidHtml,
        );
        self::assertMatchesRegularExpression(
            '/<div class="color-field" data-color-field="optional">(?:(?!<\/div>).)*?<input[^>]*data-color-hex[^>]*\bhidden\b[^>]*\bdisabled\b[^>]*>/s',
            $invalidHtml,
        );

        // 7. /admin/assets/ext/form/form.js includes progressive color sync without unsafe HTML sinks and re-enables hidden controls
        $formJsBody = (string) $this->get('/admin/assets/ext/form/form.js', $cookie)->getBody();
        self::assertStringContainsString('data-color-field', $formJsBody);
        self::assertStringContainsString('data-color-clear', $formJsBody);
        self::assertMatchesRegularExpression(
            '/function\s+revealColorControls\s*\([^)]*\)\s*\{[^}]*controls\[i\]\.hidden\s*=\s*false;[^}]*controls\[i\]\.disabled\s*=\s*false;/s',
            $formJsBody,
        );
        self::assertStringNotContainsString('innerHTML', $formJsBody);
    }

    public function testContentCreateAndEditFormsRenderLabelsAndControlsInWeightOrder(): void
    {
        $ctx = $this->adminContext();
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'weighted_article',
            'label' => 'Weighted Article',
        ], $ctx));

        // Seed storages and attach fields intentionally out of weight/alphabetical order
        foreach ([
            ['name' => 'body', 'type' => 'text', 'label' => 'Body', 'weight' => 10, 'required' => false],
            ['name' => 'tags', 'type' => 'string', 'label' => 'Tags', 'weight' => 0, 'required' => false],
            ['name' => 'title', 'type' => 'string', 'label' => 'Title', 'weight' => -10, 'required' => true],
            ['name' => 'summary', 'type' => 'string', 'label' => 'Summary', 'weight' => 0, 'required' => false],
        ] as $field) {
            $this->operationBus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $field['name'],
                'type' => $field['type'],
                'cardinality' => 1,
            ], $ctx));

            $this->operationBus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'weighted_article',
                'field_name' => $field['name'],
                'label' => $field['label'],
                'required' => $field['required'],
                'weight' => $field['weight'],
            ], $ctx));
        }

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Create form renders <label> and inputs in weight order: title (-10) -> summary (0) -> tags (0) -> body (10)
        $createResp = $this->get('/admin/content/content/weighted_article/create', $cookie);
        self::assertSame(200, $createResp->getStatusCode());
        self::assertSecurityHeadersPresent($createResp);
        $createHtml = (string) $createResp->getBody();

        self::assertFieldOrderInFormHtml($createHtml, ['title', 'summary', 'tags', 'body']);

        // 2. Create entity and verify edit form also renders <label> and inputs in exact weight order
        $postResp = $this->post('/admin/content/content/weighted_article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Ordered Headline',
                'summary' => 'Short summary',
                'tags' => 'news',
                'body' => 'Full body content.',
            ],
        ]);
        self::assertSame(302, $postResp->getStatusCode());
        $editLocation = $postResp->getHeaderLine('Location');

        $editResp = $this->get($editLocation, $cookie);
        self::assertSame(200, $editResp->getStatusCode());
        self::assertSecurityHeadersPresent($editResp);
        $editHtml = (string) $editResp->getBody();

        self::assertFieldOrderInFormHtml($editHtml, ['title', 'summary', 'tags', 'body']);
    }

    public function testTwoColumnWorkbenchStickySaveIncomingReferencesChangedOnlyDryRunDiffAndExplicitDefaultState(): void
    {
        $authorId = $this->seedFullNineFieldBundleAndAuthor();
        $ctx = $this->adminContext();

        // Add a bundle with default_state=published and a markdown field
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'announcement',
            'label' => 'Announcement',
            'default_state' => 'published',
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'content_md',
            'type' => 'text',
            'cardinality' => 1,
            'settings' => ['format' => 'markdown'],
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'announcement',
            'field_name' => 'title',
            'label' => 'Title',
            'required' => true,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'announcement',
            'field_name' => 'content_md',
            'label' => 'Body (Markdown)',
            'required' => false,
        ], $ctx));

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Create form for draft-default bundle shows Bundle default (Draft), form="content-entity-form", JSON toolbar
        $richCreateHtml = (string) $this->get('/admin/content/content/rich_article/create', $cookie)->getBody();
        self::assertStringContainsString('class="content-workbench"', $richCreateHtml);
        self::assertStringContainsString('id="content-entity-form"', $richCreateHtml);
        self::assertStringContainsString('form="content-entity-form"', $richCreateHtml);
        self::assertStringContainsString('data-dirty-guard', $richCreateHtml);
        self::assertStringContainsString('data-shortcut-save', $richCreateHtml);
        self::assertStringContainsString('<option value="">Bundle default (Draft)</option>', $richCreateHtml);
        self::assertStringContainsString('data-json-editor', $richCreateHtml);
        self::assertStringContainsString('data-json-format', $richCreateHtml);
        self::assertStringContainsString('Format JSON', $richCreateHtml);
        self::assertMatchesRegularExpression('/name="log_message"[^>]*form="content-entity-form"/', $richCreateHtml);
        self::assertMatchesRegularExpression('/name="state"[^>]*form="content-entity-form"/', $richCreateHtml);

        // 2. Create form for published-default bundle shows Bundle default (Published) and rows="16" Markdown + Expand toggle
        $annCreateHtml = (string) $this->get('/admin/content/content/announcement/create', $cookie)->getBody();
        self::assertStringContainsString('<option value="">Bundle default (Published)</option>', $annCreateHtml);
        self::assertStringContainsString('rows="16"', $annCreateHtml);
        self::assertStringContainsString('data-md-expand', $annCreateHtml);

        // 3. Create two rich_article entities referencing $authorId
        $art1Res = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'rich_article',
            'fields' => [
                'title' => 'First Referencing Article',
                'slug' => 'first-ref-article',
                'author' => $authorId,
                'body' => "Initial line 1\nInitial line 2",
            ],
        ], $ctx));
        $art1Entity = $art1Res->data['entity'] ?? null;
        self::assertIsArray($art1Entity);
        $art1Id = is_string($art1Entity['id'] ?? null) ? $art1Entity['id'] : '';
        self::assertNotSame('', $art1Id);

        $art2Res = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'rich_article',
            'state' => 'published',
            'fields' => [
                'title' => 'Second Referencing Article',
                'slug' => 'second-ref-article',
                'author' => $authorId,
            ],
        ], $ctx));
        $art2Entity = $art2Res->data['entity'] ?? null;
        self::assertIsArray($art2Entity);
        $art2Id = is_string($art2Entity['id'] ?? null) ? $art2Entity['id'] : '';
        self::assertNotSame('', $art2Id);

        // 4. Edit page for Author displays Incoming References panel ("Referenced by 2 items") with links,
        // sidebar metadata (Copy ID, Revision #1, author, Revision History), verb transitions, and collapsible Danger Zone
        $authorEditResp = $this->get("/admin/content/content/author/{$authorId}/edit", $cookie);
        self::assertSame(200, $authorEditResp->getStatusCode());
        $authorEditHtml = (string) $authorEditResp->getBody();

        self::assertStringContainsString('Referenced by 2 items', $authorEditHtml);
        self::assertStringContainsString(sprintf('/admin/content/content/rich_article/%s/edit', $art1Id), $authorEditHtml);
        self::assertStringContainsString(sprintf('/admin/content/content/rich_article/%s/edit', $art2Id), $authorEditHtml);
        self::assertStringContainsString('First Referencing Article', $authorEditHtml);
        self::assertStringContainsString('Second Referencing Article', $authorEditHtml);
        self::assertStringContainsString(sprintf('data-copy-text="%s"', $authorId), $authorEditHtml);
        self::assertStringContainsString('<strong>#1</strong>', $authorEditHtml);
        self::assertStringContainsString('Revision History', $authorEditHtml);
        self::assertStringContainsString('<details class="card danger-zone danger-zone-details">', $authorEditHtml);
        self::assertStringContainsString('Remove incoming references before deleting.', $authorEditHtml);
        self::assertStringContainsString('>Publish</button>', $authorEditHtml);
        self::assertStringContainsString('>Submit for Review</button>', $authorEditHtml);

        // 5. Dry-Run Preview on Edit separates changed fields from unchanged fields in <details> and applies pre-wrap
        $dryRunResp = $this->post("/admin/content/content/rich_article/{$art1Id}/edit", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'fields' => [
                'title' => 'Updated Referencing Article',
                'slug' => 'first-ref-article',
                'author' => $authorId,
                'body' => "Initial line 1\nInitial line 2",
            ],
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunHtml = (string) $dryRunResp->getBody();

        self::assertStringContainsString('Dry-Run Preview — Update', $dryRunHtml);
        self::assertStringContainsString('class="diff-cell-pre"', $dryRunHtml);
        self::assertStringContainsString('<details class="diff-unchanged-details">', $dryRunHtml);
        self::assertStringContainsString('Show 3 unchanged fields', $dryRunHtml);
        // Changed row appears before the collapsed unchanged <details> section
        $changedPos = strpos($dryRunHtml, 'Updated Referencing Article');
        $unchangedDetailsPos = strpos($dryRunHtml, '<details class="diff-unchanged-details">');
        self::assertNotFalse($changedPos);
        self::assertNotFalse($unchangedDetailsPos);
        self::assertLessThan($unchangedDetailsPos, $changedPos);

        // 6. Graceful handling when entity.references is denied by RBAC
        $spyRegistry = new \PhrameCms\Core\Operation\OperationRegistry();
        $spyRegistry->register(new class implements \PhrameCms\Core\Contract\OperationInterface {
            public function metadata(): \PhrameCms\Core\Operation\OperationMetadata
            {
                return new \PhrameCms\Core\Operation\OperationMetadata('entity.schema', 'Stub schema', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): \PhrameCms\Core\Operation\OperationResult
            {
                return new \PhrameCms\Core\Operation\OperationResult(data: [
                    'schema' => ['title' => 'Author', 'type' => 'object', 'properties' => ['name' => ['type' => 'string', 'title' => 'Name']]],
                ]);
            }
        });
        $spyRegistry->register(new class ($authorId) implements \PhrameCms\Core\Contract\OperationInterface {
            public function __construct(private readonly string $id) {}

            public function metadata(): \PhrameCms\Core\Operation\OperationMetadata
            {
                return new \PhrameCms\Core\Operation\OperationMetadata('entity.get', 'Stub get', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): \PhrameCms\Core\Operation\OperationResult
            {
                return new \PhrameCms\Core\Operation\OperationResult(data: [
                    'entity' => [
                        'id' => $this->id,
                        'entity_type' => 'content',
                        'bundle' => 'author',
                        'revision_id' => 'rev_1',
                        'state' => 'draft',
                        'created_at' => '2026-11-24T12:00:00Z',
                        'updated_at' => '2026-11-24T12:00:00Z',
                        'created_by' => 'user_admin',
                        'updated_by' => 'user_admin',
                        'fields' => ['name' => 'Jane Doe'],
                    ],
                ]);
            }
        });
        $spyRegistry->register(new class implements \PhrameCms\Core\Contract\OperationInterface {
            public function metadata(): \PhrameCms\Core\Operation\OperationMetadata
            {
                return new \PhrameCms\Core\Operation\OperationMetadata('entity.references', 'Deny refs', ['type' => 'object'], ['type' => 'object']);
            }

            public function execute(array $input, ExecutionContext $context): \PhrameCms\Core\Operation\OperationResult
            {
                throw new \PhrameCms\Core\Exception\AuthorizationException('entity.references denied');
            }
        });

        $responder = $this->kernel->container()->get(AdminResponder::class);
        self::assertInstanceOf(AdminResponder::class, $responder);
        $degradedController = new ContentAdminController(
            operationBus: new OperationBus(
                $spyRegistry,
                new \PhrameCms\Core\Security\AllowAllPolicyEnforcer(),
                new \PhrameCms\Core\Schema\JsonSchemaValidator(),
                new \PhrameCms\Core\Audit\NullAuditLogger(),
            ),
            schemaFormMapper: new \PhrameCms\Form\SchemaFormMapper(),
            responder: $responder,
        );
        $degradedReq = $this->psr17
            ->createServerRequest('GET', "http://localhost/admin/content/content/author/{$authorId}/edit")
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['entity_type' => 'content', 'bundle' => 'author', 'id' => $authorId])
            ->withAttribute(\PhrameCms\User\Http\BearerAuthMiddleware::ACTOR_ATTRIBUTE, new AuthenticatedActor('user_no_refs', ActorType::Human, roleIds: ['role_no_refs']));
        $degradedResp = $degradedController->editForm($degradedReq);
        self::assertSame(200, $degradedResp->getStatusCode());
        self::assertStringContainsString('Incoming reference lookup is unavailable for your role.', (string) $degradedResp->getBody());
    }

    public function testContentHubAndListHumanizeStatesTimestampsBreadcrumbsRowActionMenusAndEnumLabels(): void
    {
        $this->seedFullNineFieldBundleAndAuthor();
        $ctx = $this->adminContext();

        // Create two rich_article items: one in_review and one published
        $inReviewRes = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'rich_article',
            'state' => 'in_review',
            'fields' => [
                'title' => 'Review Ready Post',
                'slug' => 'review-ready-post',
                'category' => 'tutorial',
            ],
        ], $ctx));
        $inReviewEntity = $inReviewRes->data['entity'] ?? null;
        self::assertIsArray($inReviewEntity);
        $inReviewId = is_string($inReviewEntity['id'] ?? null) ? $inReviewEntity['id'] : '';
        self::assertNotSame('', $inReviewId);

        $publishedRes = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'rich_article',
            'state' => 'published',
            'fields' => [
                'title' => 'Live Published Post',
                'slug' => 'live-published-post',
                'category' => 'release',
            ],
        ], $ctx));
        $publishedEntity = $publishedRes->data['entity'] ?? null;
        self::assertIsArray($publishedEntity);
        $publishedId = is_string($publishedEntity['id'] ?? null) ? $publishedEntity['id'] : '';
        self::assertNotSame('', $publishedId);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Content Hub (/admin/content) shows per-bundle item counts
        $hubResp = $this->get('/admin/content', $cookie);
        self::assertSame(200, $hubResp->getStatusCode());
        $hubHtml = (string) $hubResp->getBody();
        self::assertStringContainsString('<th>Items</th>', $hubHtml);
        self::assertMatchesRegularExpression('/rich_article<\/code><\/td>\s*<td>2<\/td>/', $hubHtml);
        self::assertMatchesRegularExpression('/author<\/code><\/td>\s*<td>1<\/td>/', $hubHtml);

        // 2. Content List uses human bundle title in breadcrumbs (never content.rich_article),
        // humanized states, <time class="admin-time">, and safe single-line <details class="row-actions-menu">
        $listResp = $this->get('/admin/content/content/rich_article', $cookie);
        self::assertSame(200, $listResp->getStatusCode());
        $listHtml = (string) $listResp->getBody();

        self::assertStringContainsString('<span aria-current="page">Rich Article</span>', $listHtml);
        self::assertStringNotContainsString('<code>content.rich_article</code>', $listHtml);
        self::assertTopbarBreadcrumbs($listHtml, [
            '<a href="/admin/content">Content</a>',
            '<span aria-current="page">Rich Article</span>',
        ]);

        // Humanized workflow states (zero raw snake_case visible text)
        self::assertStringContainsString('<span class="badge badge-in_review">In Review</span>', $listHtml);
        self::assertStringContainsString('<span class="badge badge-published">Published</span>', $listHtml);
        self::assertStringNotContainsString('>in_review<', $listHtml);
        self::assertStringNotContainsString('>draft<', $listHtml);
        self::assertStringNotContainsString('>archived<', $listHtml);

        // Non-wrapping <time> element with UTC title tooltip
        self::assertMatchesRegularExpression(
            '/<time datetime="[^"]+" title="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC" class="admin-time">[A-Z][a-z]{2} \d{1,2}, \d{4} · \d{2}:\d{2}<\/time>/',
            $listHtml,
        );

        // Single-line primary Edit + <details class="row-actions-menu"> with verb-labeled transitions
        self::assertStringContainsString('<details class="row-actions-menu" data-row-actions-menu>', $listHtml);
        self::assertStringContainsString('>Edit</a>', $listHtml);
        self::assertStringContainsString('>Revisions</a>', $listHtml);
        self::assertStringContainsString('>Publish</button>', $listHtml);
        self::assertStringContainsString('>Move to Draft</button>', $listHtml);
        self::assertStringContainsString('>Archive</button>', $listHtml);
        // Published item unpublish transitions require confirmation prompt
        self::assertStringContainsString('data-confirm="Move &quot;Live Published Post&quot; out of Published state', $listHtml);

        // 3. Form enum options humanize labels while preserving exact machine values
        $createResp = $this->get('/admin/content/content/rich_article/create', $cookie);
        self::assertSame(200, $createResp->getStatusCode());
        $createHtml = (string) $createResp->getBody();
        self::assertTopbarBreadcrumbs($createHtml, [
            '<a href="/admin/content">Content</a>',
            '<a href="/admin/content/content/rich_article">Rich Article</a>',
            '<span aria-current="page">Create</span>',
        ]);
        self::assertStringContainsString('<option value="news">News</option>', $createHtml);
        self::assertStringContainsString('<option value="tutorial">Tutorial</option>', $createHtml);
        self::assertStringContainsString('<option value="release">Release</option>', $createHtml);

        // 4. Transition from list preserves return_* query parameters (state, sort, dir, limit)
        $transitionResp = $this->post("/admin/content/content/rich_article/{$inReviewId}/transition", $cookie, [
            '_csrf' => $csrf,
            'state' => 'published',
            'return_to' => 'list',
            'return_state' => 'in_review',
            'return_sort' => 'title',
            'return_dir' => 'asc',
            'return_limit' => '50',
        ]);
        self::assertSame(302, $transitionResp->getStatusCode());
        self::assertSame(
            '/admin/content/content/rich_article?state=in_review&sort=title&dir=asc&limit=50&status=transitioned',
            $transitionResp->getHeaderLine('Location'),
        );

        // 5. Actor with schema.read but without entity read permission sees graceful '—' on /admin/content
        [$viewerCookie] = $this->login('schema_viewer', 'viewer-password');
        $viewerHub = $this->get('/admin/content', $viewerCookie);
        self::assertSame(200, $viewerHub->getStatusCode());
        self::assertStringContainsString('<td>—</td>', (string) $viewerHub->getBody());
    }

    public function testRevisionDiffViewDryRunRestoreLiveRestoreCsrfAndRbacEnforcement(): void
    {
        $this->seedFullNineFieldBundleAndAuthor();
        $this->seedArticleBundle();
        $ctx = $this->adminContext();

        // Revision #1: initial rich_article without reading_minutes
        $rev1Res = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'rich_article',
            'fields' => [
                'title' => 'V1 Original Title',
                'slug' => 'revision-diff-article',
                'body' => "First line\nSecond line",
            ],
            'log_message' => 'Initial draft',
        ], $ctx));
        $rev1Entity = $rev1Res->data['entity'] ?? null;
        self::assertIsArray($rev1Entity);
        $entityId = is_string($rev1Entity['id'] ?? null) ? $rev1Entity['id'] : '';
        $rev1Id = is_string($rev1Entity['revision_id'] ?? null) ? $rev1Entity['revision_id'] : '';
        self::assertNotSame('', $entityId);
        self::assertNotSame('', $rev1Id);

        // Revision #2: update title + multiline body and add optional reading_minutes
        $rev2Res = $this->operationBus->execute(new OperationRequest('entity.update', [
            'id' => $entityId,
            'fields' => [
                'title' => 'V2 Revised Title',
                'body' => "First line\nSecond line edited",
                'reading_minutes' => 8,
            ],
            'log_message' => 'Expanded article and added reading time',
        ], $ctx));
        $rev2Entity = $rev2Res->data['entity'] ?? null;
        self::assertIsArray($rev2Entity);
        $rev2Id = is_string($rev2Entity['revision_id'] ?? null) ? $rev2Entity['revision_id'] : '';
        self::assertNotSame('', $rev2Id);

        // Revision #3: workflow transition only (Draft -> Published, zero field changes)
        $rev3Res = $this->operationBus->execute(new OperationRequest('entity.transition', [
            'id' => $entityId,
            'state' => 'published',
            'log_message' => 'Published V2',
        ], $ctx));
        $rev3Entity = $rev3Res->data['entity'] ?? null;
        self::assertIsArray($rev3Entity);
        $rev3Id = is_string($rev3Entity['revision_id'] ?? null) ? $rev3Entity['revision_id'] : '';
        self::assertNotSame('', $rev3Id);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET revisions renders revision-to-revision diffs with human labels, collapsed snapshots, and Restore only on non-current revisions
        $revResp = $this->get("/admin/content/content/rich_article/{$entityId}/revisions", $cookie);
        self::assertSame(200, $revResp->getStatusCode());
        self::assertSecurityHeadersPresent($revResp);
        $revHtml = (string) $revResp->getBody();

        self::assertStringContainsString('Revision History (3)', $revHtml);
        self::assertStringContainsString('class="admin-table revision-diff-table"', $revHtml);
        self::assertStringContainsString('class="diff-cell-pre"', $revHtml);
        self::assertStringContainsString('<strong>Title</strong>', $revHtml);
        self::assertStringContainsString('<strong>Body</strong>', $revHtml);
        self::assertStringContainsString('<strong>Reading Minutes</strong>', $revHtml);
        self::assertStringContainsString('No field values changed in this revision.', $revHtml);
        self::assertStringContainsString('<details class="revision-snapshot-details">', $revHtml);
        self::assertStringContainsString('View full field snapshot (', $revHtml);
        self::assertStringContainsString('Preview Restore (Dry Run)', $revHtml);
        // Restore action present for rev1 & rev2, but NOT for current rev3
        self::assertStringContainsString("/revisions/{$rev1Id}/restore", $revHtml);
        self::assertStringContainsString("/revisions/{$rev2Id}/restore", $revHtml);
        self::assertStringNotContainsString("/revisions/{$rev3Id}/restore", $revHtml);
        self::assertStringContainsString('data-confirm="Restore Revision #1?', $revHtml);

        // 2. Dry-Run Preview Restore shows exact diff from current (V2) back to Rev #1 without mutating entity
        $dryRestoreResp = $this->post("/admin/content/content/rich_article/{$entityId}/revisions/{$rev1Id}/restore", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
        ]);
        self::assertSame(200, $dryRestoreResp->getStatusCode());
        $dryHtml = (string) $dryRestoreResp->getBody();

        self::assertStringContainsString('Dry-Run Preview — Restore revision #1', $dryHtml);
        self::assertStringContainsString('No changes saved', $dryHtml);
        self::assertStringContainsString('Restored from revision #1', $dryHtml);
        self::assertStringContainsString('V2 Revised Title', $dryHtml);
        self::assertStringContainsString('V1 Original Title', $dryHtml);
        self::assertStringContainsString('Confirm &amp; Restore Revision #1', $dryHtml);

        // Verify dry-run did NOT create a new revision
        $afterDry = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $afterDryEntity = $afterDry->data['entity'] ?? null;
        self::assertIsArray($afterDryEntity);
        self::assertSame($rev3Id, $afterDryEntity['revision_id']);

        // 3. Live Restore creates Revision #4 via OperationBus, clears optional field added in Rev #2, and redirects with confirmation notice
        $liveRestoreResp = $this->post("/admin/content/content/rich_article/{$entityId}/revisions/{$rev1Id}/restore", $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(302, $liveRestoreResp->getStatusCode());
        $restoreLocation = $liveRestoreResp->getHeaderLine('Location');
        self::assertSame(
            "/admin/content/content/rich_article/{$entityId}/revisions?status=restored&restored_from=1",
            $restoreLocation,
        );

        $afterRestorePage = $this->get($restoreLocation, $cookie);
        self::assertSame(200, $afterRestorePage->getStatusCode());
        $afterRestoreHtml = (string) $afterRestorePage->getBody();
        self::assertStringContainsString('Restored from revision #1 (new revision saved).', $afterRestoreHtml);
        self::assertStringContainsString('Revision History (4)', $afterRestoreHtml);
        self::assertStringContainsString('Revision #4', $afterRestoreHtml);
        self::assertStringContainsString('Restored from revision #1', $afterRestoreHtml);

        $restoredEntityRes = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $restoredEntity = $restoredEntityRes->data['entity'] ?? null;
        self::assertIsArray($restoredEntity);
        $restoredFields = $restoredEntity['fields'] ?? null;
        self::assertIsArray($restoredFields);
        self::assertSame('V1 Original Title', $restoredFields['title']);
        self::assertSame("First line\nSecond line", $restoredFields['body']);
        self::assertArrayNotHasKey('reading_minutes', $restoredFields);
        $currentRev4Id = is_string($restoredEntity['revision_id'] ?? null) ? $restoredEntity['revision_id'] : '';
        self::assertNotSame('', $currentRev4Id);

        // 4. Attempting to restore current revision returns 422; unknown revision returns 404
        $currentRestoreResp = $this->post("/admin/content/content/rich_article/{$entityId}/revisions/{$currentRev4Id}/restore", $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(422, $currentRestoreResp->getStatusCode());
        self::assertStringContainsString('already the current revision', (string) $currentRestoreResp->getBody());

        $missingRestoreResp = $this->post("/admin/content/content/rich_article/{$entityId}/revisions/rev_missing_999/restore", $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(404, $missingRestoreResp->getStatusCode());

        // 5. Missing CSRF token returns 403
        $noCsrfResp = $this->post("/admin/content/content/rich_article/{$entityId}/revisions/{$rev2Id}/restore", $cookie, []);
        self::assertSame(403, $noCsrfResp->getStatusCode());

        // 6. RBAC: draft_author has content.article.read + create, but NOT update ->
        // Restore buttons are hidden on GET and direct POST restore returns 403 without mutating
        $artCreate = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'fields' => ['title' => 'Article V1', 'slug' => 'rbac-rev-article'],
        ], $ctx));
        $artEntity = $artCreate->data['entity'] ?? null;
        self::assertIsArray($artEntity);
        $artId = is_string($artEntity['id'] ?? null) ? $artEntity['id'] : '';
        $artRev1Id = is_string($artEntity['revision_id'] ?? null) ? $artEntity['revision_id'] : '';
        $this->operationBus->execute(new OperationRequest('entity.update', [
            'id' => $artId,
            'fields' => ['title' => 'Article V2'],
        ], $ctx));

        [$authorCookie, $authorCsrf] = $this->login('draft_author', 'author-password');
        $authorRevPage = $this->get("/admin/content/content/article/{$artId}/revisions", $authorCookie);
        self::assertSame(200, $authorRevPage->getStatusCode());
        $authorRevHtml = (string) $authorRevPage->getBody();
        self::assertStringNotContainsString('Preview Restore (Dry Run)', $authorRevHtml);
        self::assertStringNotContainsString("/revisions/{$artRev1Id}/restore", $authorRevHtml);

        $authorRestoreDenied = $this->post("/admin/content/content/article/{$artId}/revisions/{$artRev1Id}/restore", $authorCookie, [
            '_csrf' => $authorCsrf,
        ]);
        self::assertSame(403, $authorRestoreDenied->getStatusCode());

        // Confirm article remained at V2
        $afterDenied = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $artId], $ctx));
        $afterDeniedEntity = $afterDenied->data['entity'] ?? null;
        self::assertIsArray($afterDeniedEntity);
        self::assertIsArray($afterDeniedEntity['fields'] ?? null);
        self::assertSame('Article V2', $afterDeniedEntity['fields']['title'] ?? null);
    }

    public function testCrlfTextareaSubmissionDoesNotMutateLfStoredTextFieldOrProduceSpuriousDiffs(): void
    {
        $this->seedArticleBundle();
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'summary',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'summary',
            'label' => 'Summary',
            'required' => false,
        ], $ctx));

        $lfBody = "# Heading\n\nParagraph one.\nLine two.\n\n- Bullet A\n- Bullet B";
        $crlfBody = str_replace("\n", "\r\n", $lfBody);

        // 1. Seed article via OperationBus (API/MCP/JSON style) with LF line endings
        $createRes = $this->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'fields' => [
                'title' => 'CRLF Normalization Test',
                'slug' => 'crlf-normalization-test',
                'summary' => 'Original summary',
                'body' => $lfBody,
            ],
            'log_message' => 'Seeded via API',
        ], $ctx));
        $createdEntity = $createRes->data['entity'] ?? null;
        self::assertIsArray($createdEntity);
        $entityId = is_string($createdEntity['id'] ?? null) ? $createdEntity['id'] : '';
        self::assertNotSame('', $entityId);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 2. Dry-Run Preview with zero real edits (only CRLF line endings from HTML <textarea>) reports no changed fields
        $noOpDryRunResp = $this->post("/admin/content/content/article/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'fields' => [
                'title' => 'CRLF Normalization Test',
                'slug' => 'crlf-normalization-test',
                'summary' => 'Original summary',
                'body' => $crlfBody,
            ],
        ]);
        self::assertSame(200, $noOpDryRunResp->getStatusCode());
        $noOpDryRunHtml = (string) $noOpDryRunResp->getBody();
        self::assertStringContainsString('No field values changed.', $noOpDryRunHtml);
        self::assertStringContainsString('Show 4 unchanged fields', $noOpDryRunHtml);

        // 3. Dry-Run Preview editing ONLY summary while submitting CRLF body shows only Summary as changed
        $dryRunResp = $this->post("/admin/content/content/article/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'fields' => [
                'title' => 'CRLF Normalization Test',
                'slug' => 'crlf-normalization-test',
                'summary' => 'Updated summary',
                'body' => $crlfBody,
            ],
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunHtml = (string) $dryRunResp->getBody();

        self::assertStringContainsString('Dry-Run Preview — Update', $dryRunHtml);
        self::assertStringContainsString('Show 3 unchanged fields', $dryRunHtml);

        $unchangedDetailsPos = strpos($dryRunHtml, '<details class="diff-unchanged-details">');
        self::assertNotFalse($unchangedDetailsPos);
        $changedSection = substr($dryRunHtml, 0, $unchangedDetailsPos);
        $unchangedSection = substr($dryRunHtml, $unchangedDetailsPos);

        self::assertStringContainsString('<strong>Summary</strong>', $changedSection);
        self::assertStringContainsString('Original summary', $changedSection);
        self::assertStringContainsString('Updated summary', $changedSection);
        self::assertStringNotContainsString('<strong>Body</strong>', $changedSection);
        self::assertStringContainsString('<span>Body</span>', $unchangedSection);

        // 4. Live Save editing ONLY summary with CRLF body keeps stored body byte-identical (canonical LF)
        $saveResp = $this->post("/admin/content/content/article/{$entityId}/edit", $cookie, [
            '_csrf' => $csrf,
            'log_message' => 'Edited summary only',
            'fields' => [
                'title' => 'CRLF Normalization Test',
                'slug' => 'crlf-normalization-test',
                'summary' => 'Updated summary',
                'body' => $crlfBody,
            ],
        ]);
        self::assertSame(302, $saveResp->getStatusCode());
        self::assertSame(
            "/admin/content/content/article/{$entityId}/edit?status=updated",
            $saveResp->getHeaderLine('Location'),
        );

        $afterSave = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $afterSaveEntity = $afterSave->data['entity'] ?? null;
        self::assertIsArray($afterSaveEntity);
        $afterSaveFields = $afterSaveEntity['fields'] ?? null;
        self::assertIsArray($afterSaveFields);
        self::assertSame('Updated summary', $afterSaveFields['summary'] ?? null);
        self::assertSame($lfBody, $afterSaveFields['body'] ?? null);

        // 5. Revision History diff view for Revision #2 lists ONLY Summary as changed (never Body)
        $revResp = $this->get("/admin/content/content/article/{$entityId}/revisions", $cookie);
        self::assertSame(200, $revResp->getStatusCode());
        $revHtml = (string) $revResp->getBody();

        self::assertStringContainsString('Revision History (2)', $revHtml);
        self::assertStringContainsString('Edited summary only', $revHtml);

        $matched = preg_match(
            '/<table class="admin-table revision-diff-table">.*?<\/table>/s',
            $revHtml,
            $diffTableMatches,
        );
        self::assertSame(1, $matched, 'Expected a single revision diff table for Revision #2.');
        $diffTableHtml = $diffTableMatches[0];

        self::assertStringContainsString('<strong>Summary</strong>', $diffTableHtml);
        self::assertStringContainsString('Original summary', $diffTableHtml);
        self::assertStringContainsString('Updated summary', $diffTableHtml);
        self::assertStringNotContainsString('<strong>Body</strong>', $diffTableHtml);

        // 6. Creating a new article via HTML form with CRLF and lone CR also persists canonical LF
        $formCreateResp = $this->post('/admin/content/content/article/create', $cookie, [
            '_csrf' => $csrf,
            'fields' => [
                'title' => 'Created Via Form',
                'slug' => 'created-via-form',
                'body' => "First\r\nSecond\rThird",
            ],
        ]);
        self::assertSame(302, $formCreateResp->getStatusCode());
        $createLocation = $formCreateResp->getHeaderLine('Location');
        if (preg_match('#^/admin/content/content/article/([^/]+)/edit\?status=created$#', $createLocation, $idMatch) !== 1) {
            self::fail(sprintf('Unexpected redirect location: %s', $createLocation));
        }
        $createdId = rawurldecode($idMatch[1]);

        $createdRes = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $createdId], $ctx));
        $createdFormEntity = $createdRes->data['entity'] ?? null;
        self::assertIsArray($createdFormEntity);
        $createdFormFields = $createdFormEntity['fields'] ?? null;
        self::assertIsArray($createdFormFields);
        self::assertSame("First\nSecond\nThird", $createdFormFields['body'] ?? null);
    }

    public function testRestoringRevisionWithDetachedFieldSucceedsAndOutOfRangePaginationClampsShowingTo(): void
    {
        $this->seedArticleBundle();
        $ctx = $this->adminContext();

        $this->operationBus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'summary',
            'type' => 'string',
            'cardinality' => 1,
        ], $ctx));
        $this->operationBus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'summary',
            'label' => 'Summary',
        ], $ctx));

        // 1. Create article in revision #1 with optional "summary" field populated, then update to revision #2
        $created = $this->operationBus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => [
                    'title' => 'Revision 1 Title',
                    'slug' => 'detached-field-restore',
                    'summary' => 'Historical summary before detach',
                    'body' => 'Revision 1 body',
                ],
                'log_message' => 'Initial version with summary',
            ],
            context: $ctx,
        ));
        $createdEntity = $created->data['entity'] ?? null;
        self::assertIsArray($createdEntity);
        $entityId = $createdEntity['id'] ?? null;
        $rev1Id = $createdEntity['revision_id'] ?? null;
        self::assertIsString($entityId);
        self::assertIsString($rev1Id);

        $this->operationBus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [
                'id' => $entityId,
                'fields' => [
                    'title' => 'Revision 2 Title',
                    'body' => 'Revision 2 body',
                ],
                'log_message' => 'Second version',
            ],
            context: $ctx,
        ));

        // 2. Detach "summary" from content.article after revision #1 was recorded
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.detach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'summary',
            ],
            context: $ctx,
        ));

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 3. Dry-run preview of restoring revision #1 succeeds (200, not 422)
        $dryRunRestore = $this->post("/admin/content/content/article/{$entityId}/revisions/{$rev1Id}/restore", $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
        ]);
        self::assertSame(200, $dryRunRestore->getStatusCode());
        self::assertStringContainsString('Revision 1 Title', (string) $dryRunRestore->getBody());

        // 4. Live restore of revision #1 succeeds (302, not 422) and restores attached fields cleanly
        $liveRestore = $this->post("/admin/content/content/article/{$entityId}/revisions/{$rev1Id}/restore", $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(302, $liveRestore->getStatusCode());
        self::assertSame(
            "/admin/content/content/article/{$entityId}/revisions?status=restored&restored_from=1",
            $liveRestore->getHeaderLine('Location'),
        );

        $afterRestore = $this->operationBus->execute(new OperationRequest('entity.get', ['id' => $entityId], $ctx));
        $restoredEntity = $afterRestore->data['entity'] ?? null;
        self::assertIsArray($restoredEntity);
        $restoredFields = $restoredEntity['fields'] ?? null;
        self::assertIsArray($restoredFields);
        self::assertSame('Revision 1 Title', $restoredFields['title'] ?? null);
        self::assertSame('Revision 1 body', $restoredFields['body'] ?? null);
        self::assertArrayNotHasKey('summary', $restoredFields);

        // 5. Out-of-range pagination (?offset=20 on a 1-item bundle) renders Showing 0–0 of 1 (not 0–20 of 1)
        $outOfRangeResp = $this->get('/admin/content/content/article?offset=20', $cookie);
        self::assertSame(200, $outOfRangeResp->getStatusCode());
        $outOfRangeHtml = (string) $outOfRangeResp->getBody();
        self::assertStringContainsString('Showing 0–0 of 1', $outOfRangeHtml);
        self::assertStringNotContainsString('Showing 0–20 of 1', $outOfRangeHtml);
    }

    /**
     * @param list<string> $expectedFields
     */
    private static function assertFieldOrderInFormHtml(string $html, array $expectedFields): void
    {
        $lastLabelPos = -1;
        $lastInputPos = -1;

        foreach ($expectedFields as $fieldName) {
            $labelNeedle = sprintf('for="field_%s"', $fieldName);
            $inputNeedle = sprintf('name="fields[%s]"', $fieldName);

            $labelPos = strpos($html, $labelNeedle);
            $inputPos = strpos($html, $inputNeedle);

            self::assertNotFalse($labelPos, sprintf('Expected label for "%s" in form HTML.', $fieldName));
            self::assertNotFalse($inputPos, sprintf('Expected input for "%s" in form HTML.', $fieldName));
            self::assertGreaterThan(
                $lastLabelPos,
                $labelPos,
                sprintf('Expected label for "%s" to appear after previous field label.', $fieldName),
            );
            self::assertGreaterThan(
                $lastInputPos,
                $inputPos,
                sprintf('Expected input for "%s" to appear after previous field input.', $fieldName),
            );

            $lastLabelPos = $labelPos;
            $lastInputPos = $inputPos;
        }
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
