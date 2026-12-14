<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\ConfigAdminController;
use PhrameCms\Admin\Http\SchemaAdminController;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Event\ListenerProvider;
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
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\AbstractFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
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
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;

final class SchemaConfigAdminIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private OperationBus $operationBus;
    private InMemoryConfigStorage $syncStorage;
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->syncStorage = new InMemoryConfigStorage();

        $this->bootKernelWithSyncStorage($this->syncStorage);
    }

    public function testSchemaBuilderDryRunAndLiveLifecycleVisibleOnSchemaPage(): void
    {
        // Unauthenticated GET /admin/schema redirects to login
        $unauthResp = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/schema'),
        );
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($unauthResp);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // Initial GET /admin/schema renders empty state + all 12 built-in field types in dropdown
        $initialResp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $initialResp->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $initialResp->getHeaderLine('Content-Type'));
        self::assertSecurityHeadersPresent($initialResp);
        $initialHtml = (string) $initialResp->getBody();

        self::assertStringContainsString('No entity types defined yet', $initialHtml);
        foreach (['string', 'text', 'integer', 'float', 'boolean', 'datetime', 'json', 'slug', 'entity_reference', 'url', 'email', 'color'] as $fieldType) {
            self::assertStringContainsString(sprintf('value="%s"', $fieldType), $initialHtml);
        }
        self::assertStringContainsString('URL (Web address) (url)', $initialHtml);
        self::assertStringContainsString('Email (Email address) (email)', $initialHtml);
        self::assertStringContainsString('Color (6-digit hex #rrggbb) (color)', $initialHtml);
        self::assertStringContainsString('name="cardinality"', $initialHtml);

        // 1. Dry-run entity_type.create leaves config untouched
        $dryRunEntityType = $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'id' => 'content',
            'label' => 'Content',
            'description' => 'Primary editorial content',
            'revisionable' => '1',
            'translatable' => '0',
        ]);
        self::assertSame(200, $dryRunEntityType->getStatusCode());
        self::assertSecurityHeadersPresent($dryRunEntityType);
        $dryRunEtHtml = (string) $dryRunEntityType->getBody();
        self::assertStringContainsString('Dry-Run Preview — Save Entity Type', $dryRunEtHtml);
        self::assertStringContainsString('entity.type.content', $dryRunEtHtml);
        self::assertStringContainsString('Apply Entity Type Live', $dryRunEtHtml);
        self::assertSame([], $this->listConfigNames('entity.type.'));

        // 2. Live entity_type.create via form-urlencoded stream body
        $liveEntityType = $this->postUrlEncoded('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
            'description' => 'Primary editorial content',
            'revisionable' => '1',
            'translatable' => '1',
        ]);
        self::assertSame(302, $liveEntityType->getStatusCode());
        self::assertSame('/admin/schema?status=entity_type_created', $liveEntityType->getHeaderLine('Location'));
        self::assertSame(['entity.type.content'], $this->listConfigNames('entity.type.'));

        // Entity type with zero bundles is visible on GET /admin/schema
        $afterEtResp = $this->get('/admin/schema?status=entity_type_created', $cookie);
        self::assertSame(200, $afterEtResp->getStatusCode());
        $afterEtHtml = (string) $afterEtResp->getBody();
        self::assertStringContainsString('Entity type saved successfully.', $afterEtHtml);
        self::assertStringContainsString('Primary editorial content', $afterEtHtml);
        self::assertStringContainsString('Translatable', $afterEtHtml);

        // 3. Dry-run bundle.create leaves config unchanged
        $dryRunBundle = $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
            'description' => 'Long-form news articles',
            'default_state' => 'draft',
        ]);
        self::assertSame(200, $dryRunBundle->getStatusCode());
        $dryRunBundleHtml = (string) $dryRunBundle->getBody();
        self::assertStringContainsString('Dry-Run Preview — Save Bundle', $dryRunBundleHtml);
        self::assertStringContainsString('entity.bundle.content.article', $dryRunBundleHtml);
        self::assertStringContainsString('Apply Bundle Live', $dryRunBundleHtml);
        self::assertSame([], $this->listConfigNames('entity.bundle.'));

        // 4. Live bundle.create
        $liveBundle = $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
            'description' => 'Long-form news articles',
            'default_state' => 'in_review',
        ]);
        self::assertSame(302, $liveBundle->getStatusCode());
        self::assertSame('/admin/schema?status=bundle_created', $liveBundle->getHeaderLine('Location'));
        self::assertSame(['entity.bundle.content.article'], $this->listConfigNames('entity.bundle.'));

        // 5. Dry-run field_storage.create leaves config unchanged (also verifies array-form settings preserved in confirm form)
        $dryRunStorage = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => '1',
            'settings' => ['maxLength' => 180],
        ]);
        self::assertSame(200, $dryRunStorage->getStatusCode());
        $dryRunStorageHtml = (string) $dryRunStorage->getBody();
        self::assertStringContainsString('Dry-Run Preview — Save Field Storage', $dryRunStorageHtml);
        self::assertStringContainsString('field.storage.content.title', $dryRunStorageHtml);
        self::assertStringContainsString('name="settings_json"', $dryRunStorageHtml);
        self::assertStringContainsString('&quot;maxLength&quot;: 180', $dryRunStorageHtml);
        self::assertSame([], $this->listConfigNames('field.storage.'));

        // 6. Live field_storage.create (single, unlimited, and fixed cardinality)
        $liveTitleStorage = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => '1',
            'settings_json' => '{"maxLength": 180}',
        ]);
        self::assertSame(302, $liveTitleStorage->getStatusCode());
        self::assertSame('/admin/schema?status=field_storage_created', $liveTitleStorage->getHeaderLine('Location'));

        $liveTagsStorage = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'tags',
            'type' => 'string',
            'cardinality' => '-1',
        ]);
        self::assertSame(302, $liveTagsStorage->getStatusCode());

        $liveAuthorsStorage = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'authors',
            'type' => 'string',
            'cardinality' => '3',
        ]);
        self::assertSame(302, $liveAuthorsStorage->getStatusCode());

        // 7. Dry-run field_instance.attach leaves config unchanged (also verifies array-form constraints preserved in confirm form)
        $dryRunInstance = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Headline',
            'description' => 'Primary article title',
            'required' => '1',
            'api_visible' => '1',
            'constraints' => ['minLength' => 3],
        ]);
        self::assertSame(200, $dryRunInstance->getStatusCode());
        $dryRunInstHtml = (string) $dryRunInstance->getBody();
        self::assertStringContainsString('Dry-Run Preview — Attach Field Instance', $dryRunInstHtml);
        self::assertStringContainsString('field.instance.content.article.title', $dryRunInstHtml);
        self::assertStringContainsString('name="constraints_json"', $dryRunInstHtml);
        self::assertStringContainsString('&quot;minLength&quot;: 3', $dryRunInstHtml);
        self::assertSame([], $this->listConfigNames('field.instance.'));

        // 8. Live field_instance.attach
        $liveTitleInstance = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Headline',
            'description' => 'Primary article title',
            'required' => '1',
            'api_visible' => '1',
            'constraints_json' => '{"minLength": 3}',
        ]);
        self::assertSame(302, $liveTitleInstance->getStatusCode());
        self::assertSame('/admin/schema?status=field_instance_attached', $liveTitleInstance->getHeaderLine('Location'));

        $liveTagsInstance = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'tags',
            'label' => 'Tags',
            'required' => '0',
            'api_visible' => '0',
        ]);
        self::assertSame(302, $liveTagsInstance->getStatusCode());

        // 9. GET /admin/schema displays full content model & compiled JSON Schema viewer
        $finalResp = $this->get('/admin/schema?status=field_instance_attached', $cookie);
        self::assertSame(200, $finalResp->getStatusCode());
        $finalHtml = (string) $finalResp->getBody();

        self::assertStringContainsString('Field instance attached to bundle successfully.', $finalHtml);
        self::assertStringContainsString('content.article', $finalHtml);
        self::assertStringContainsString('Long-form news articles', $finalHtml);
        self::assertStringContainsString('Default: in_review', $finalHtml);
        self::assertStringContainsString('Headline', $finalHtml);
        self::assertStringContainsString('Single (1)', $finalHtml);
        self::assertStringContainsString('Unlimited (-1)', $finalHtml);
        self::assertStringContainsString('Up to 3', $finalHtml);
        self::assertStringContainsString('Required', $finalHtml);
        self::assertStringContainsString('Hidden', $finalHtml);
        self::assertStringContainsString('Compiled JSON Schema', $finalHtml);
        self::assertStringContainsString('https://json-schema.org/draft/2020-12/schema', $finalHtml);
        self::assertStringContainsString('&quot;maxLength&quot;: 180', $finalHtml);
        self::assertStringContainsString('&quot;minLength&quot;: 3', $finalHtml);

        // 10. Schema viewer works cleanly when actor has schema.read ONLY (without config.read)
        [$schemaReaderCookie] = $this->login('schema_reader', 'reader-password');
        $readerResp = $this->get('/admin/schema', $schemaReaderCookie);
        self::assertSame(200, $readerResp->getStatusCode());
        $readerHtml = (string) $readerResp->getBody();
        self::assertStringContainsString('content.article', $readerHtml);
        self::assertStringContainsString('Headline', $readerHtml);
        self::assertStringContainsString('Compiled JSON Schema', $readerHtml);
        self::assertStringContainsString('Multiple', $readerHtml);
    }

    public function testSchemaBuilderValidationAndConflictErrorsReturn422WithEscapedInputs(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // Invalid machine name + XSS payload in label
        $badEt = $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'INVALID-ID!',
            'label' => '<script>alert("xss")</script>',
        ]);
        self::assertSame(422, $badEt->getStatusCode());
        self::assertSecurityHeadersPresent($badEt);
        $badEtHtml = (string) $badEt->getBody();
        self::assertStringContainsString('Schema update failed', $badEtHtml);
        self::assertStringNotContainsString('<script>alert("xss")</script>', $badEtHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $badEtHtml);

        // Bundle referencing non-existent parent entity type -> SchemaConflictException -> 422
        $missingParent = $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'missing_type',
            'id' => 'post',
            'label' => 'Post',
        ]);
        self::assertSame(422, $missingParent->getStatusCode());
        self::assertStringContainsString('parent entity type', (string) $missingParent->getBody());

        // Non-integer cardinality -> 422
        $badCardinality = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => 'many',
        ]);
        self::assertSame(422, $badCardinality->getStatusCode());
        self::assertStringContainsString('Cardinality must be an integer', (string) $badCardinality->getBody());

        // Malformed settings JSON -> 422
        $badSettingsJson = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => '1',
            'settings_json' => '{broken json',
        ]);
        self::assertSame(422, $badSettingsJson->getStatusCode());
        self::assertStringContainsString('Settings JSON must be valid JSON', (string) $badSettingsJson->getBody());

        // JSON list instead of object in settings_json -> 422
        $listSettingsJson = $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => '1',
            'settings_json' => '["a", "b"]',
        ]);
        self::assertSame(422, $listSettingsJson->getStatusCode());
        self::assertStringContainsString('Settings JSON must be a JSON object', (string) $listSettingsJson->getBody());

        // Malformed constraints JSON -> 422
        $badConstraintsJson = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Title',
            'constraints_json' => '[1, 2, 3]',
        ]);
        self::assertSame(422, $badConstraintsJson->getStatusCode());
        self::assertStringContainsString('Constraints JSON must be a JSON object', (string) $badConstraintsJson->getBody());
    }

    public function testConfigUiDiffExportMutateDryRunRollbackAndLiveRestore(): void
    {
        // Seed initial active config (also creates initial snapshot when mutated later)
        $this->setConfig('app.settings', [
            'name' => 'PhrameCMS',
            'tagline' => 'Original Tagline',
            'xss_probe' => '<script>alert(1)</script>',
        ], 'Seed initial settings');

        // Unauthenticated GET /admin/config redirects to login
        $unauthResp = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/config'),
        );
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET /admin/config lists active config and shows diff against empty sync storage
        $indexResp = $this->get('/admin/config', $cookie);
        self::assertSame(200, $indexResp->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $indexResp->getHeaderLine('Content-Type'));
        self::assertSecurityHeadersPresent($indexResp);
        $indexHtml = (string) $indexResp->getBody();

        self::assertStringContainsString('app.settings', $indexHtml);
        self::assertStringContainsString('Active Storage vs. Sync Directory Diff', $indexHtml);
        self::assertStringContainsString('1 pending change(s)', $indexHtml);
        self::assertStringContainsString('/admin/config/view/app.settings', $indexHtml);
        self::assertStringContainsString('class="muted-text card-intro"', $indexHtml);

        $exportPos = strpos($indexHtml, 'Export to Sync');
        $previewExportPos = strpos($indexHtml, 'Preview Export (Dry Run)');
        self::assertNotFalse($exportPos);
        self::assertNotFalse($previewExportPos);
        self::assertLessThan($previewExportPos, $exportPos);

        $importPos = strpos($indexHtml, 'Import Live');
        $previewImportPos = strpos($indexHtml, 'Preview Import (Dry Run)');
        self::assertNotFalse($importPos);
        self::assertNotFalse($previewImportPos);
        self::assertLessThan($previewImportPos, $importPos);

        // Prefix filter narrows list cleanly
        $prefixResp = $this->get('/admin/config?prefix=nonexistent.', $cookie);
        self::assertSame(200, $prefixResp->getStatusCode());
        self::assertStringContainsString('No active configuration objects found', (string) $prefixResp->getBody());

        // 2. GET /admin/config/view/{name} renders canonical JSON & escapes XSS
        $viewResp = $this->get('/admin/config/view/app.settings', $cookie);
        self::assertSame(200, $viewResp->getStatusCode());
        self::assertSecurityHeadersPresent($viewResp);
        $viewHtml = (string) $viewResp->getBody();
        self::assertStringContainsString('app.settings', $viewHtml);
        if (preg_match('/<header class="admin-topbar">.*?<\/header>/s', $viewHtml, $viewTopbar) !== 1) {
            self::fail('Expected topbar header in config view HTML.');
        }
        if (preg_match('/<main id="admin-main" class="admin-main">.*?<\/main>/s', $viewHtml, $viewMain) !== 1) {
            self::fail('Expected main container in config view HTML.');
        }
        self::assertStringContainsString('aria-label="Breadcrumb"', $viewTopbar[0]);
        self::assertStringContainsString('<a href="/admin/config">Config Sync</a>', $viewTopbar[0]);
        self::assertStringContainsString('<span aria-current="page">app.settings</span>', $viewTopbar[0]);
        self::assertStringNotContainsString('class="breadcrumbs"', $viewMain[0]);
        self::assertStringContainsString('SHA-256:', $viewHtml);
        self::assertStringContainsString('Original Tagline', $viewHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $viewHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $viewHtml);

        // Nonexistent config returns 404; invalid config name returns 400
        $missingView = $this->get('/admin/config/view/site.does_not_exist', $cookie);
        self::assertSame(404, $missingView->getStatusCode());
        $invalidView = $this->get('/admin/config/view/INVALID_NAME', $cookie);
        self::assertSame(400, $invalidView->getStatusCode());

        // 3. Dry-run POST /admin/config/export shows preview without writing sync storage
        $dryRunExport = $this->post('/admin/config/export', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'delete_extra' => '1',
        ]);
        self::assertSame(200, $dryRunExport->getStatusCode());
        $dryRunExportHtml = (string) $dryRunExport->getBody();
        self::assertStringContainsString('Dry-Run Preview — Export Active Configuration', $dryRunExportHtml);
        self::assertStringContainsString('Apply Export Live', $dryRunExportHtml);
        self::assertSame([], $this->syncStorage->listAll());

        // 4. Live POST /admin/config/export writes sync storage and brings diff in sync
        $liveExport = $this->post('/admin/config/export', $cookie, [
            '_csrf' => $csrf,
            'delete_extra' => '1',
        ]);
        self::assertSame(302, $liveExport->getStatusCode());
        self::assertSame('/admin/config?status=exported', $liveExport->getHeaderLine('Location'));
        self::assertSame(['app.settings'], $this->syncStorage->listAll());

        $inSyncResp = $this->get('/admin/config?status=exported', $cookie);
        self::assertSame(200, $inSyncResp->getStatusCode());
        $inSyncHtml = (string) $inSyncResp->getBody();
        self::assertStringContainsString('Active configuration exported to sync storage successfully.', $inSyncHtml);
        self::assertStringContainsString('In Sync', $inSyncHtml);

        // 5. Mutate app.settings (creates a pre-mutation snapshot capturing "Original Tagline")
        $this->setConfig('app.settings', [
            'name' => 'PhrameCMS',
            'tagline' => 'Mutated Tagline',
        ], 'Mutate tagline before rollback test');

        $snapshots = $this->listSnapshots();
        self::assertNotEmpty($snapshots);
        $preMutationSnapshotId = $snapshots[0]['id'];
        self::assertNotSame('', $preMutationSnapshotId);

        // GET /admin/config displays the snapshot and updated diff
        $mutatedIndex = $this->get('/admin/config', $cookie);
        self::assertSame(200, $mutatedIndex->getStatusCode());
        $mutatedIndexHtml = (string) $mutatedIndex->getBody();
        self::assertStringContainsString($preMutationSnapshotId, $mutatedIndexHtml);
        self::assertStringContainsString('Mutate tagline before rollback test', $mutatedIndexHtml);
        self::assertStringContainsString('Updated: 1', $mutatedIndexHtml);
        self::assertStringContainsString('btn btn-danger-outline btn-sm', $mutatedIndexHtml);

        // 6. Preview config.rollback (dry_run=1) -> 200 diff preview, state remains mutated
        $dryRunRollback = $this->post('/admin/config/rollback', $cookie, [
            '_csrf' => $csrf,
            'snapshot_id' => $preMutationSnapshotId,
            'reason' => 'Restore original tagline',
            'dry_run' => '1',
        ]);
        self::assertSame(200, $dryRunRollback->getStatusCode());
        $dryRunRollbackHtml = (string) $dryRunRollback->getBody();
        self::assertStringContainsString('Dry-Run Preview — Rollback to ' . $preMutationSnapshotId, $dryRunRollbackHtml);
        self::assertStringContainsString('Apply Rollback Live', $dryRunRollbackHtml);
        self::assertStringContainsString('Original Tagline', $dryRunRollbackHtml);
        self::assertStringContainsString('Mutated Tagline', $dryRunRollbackHtml);

        // Confirm dry-run rollback did NOT restore state yet
        $stillMutated = $this->getConfig('app.settings');
        self::assertSame('Mutated Tagline', $stillMutated['tagline'] ?? null);

        // 7. Apply live config.rollback -> 302 and exact prior state restored
        $liveRollback = $this->post('/admin/config/rollback', $cookie, [
            '_csrf' => $csrf,
            'snapshot_id' => $preMutationSnapshotId,
            'reason' => 'Restore original tagline',
        ]);
        self::assertSame(302, $liveRollback->getStatusCode());
        self::assertSame('/admin/config?status=rolled_back', $liveRollback->getHeaderLine('Location'));

        $restored = $this->getConfig('app.settings');
        self::assertSame('Original Tagline', $restored['tagline'] ?? null);

        $afterRollbackResp = $this->get('/admin/config?status=rolled_back', $cookie);
        self::assertSame(200, $afterRollbackResp->getStatusCode());
        self::assertStringContainsString('Active configuration rolled back to the selected snapshot successfully.', (string) $afterRollbackResp->getBody());

        // Unknown snapshot returns 404; empty snapshot_id returns 422
        $unknownSnap = $this->post('/admin/config/rollback', $cookie, [
            '_csrf' => $csrf,
            'snapshot_id' => 'snap_does_not_exist',
        ]);
        self::assertSame(404, $unknownSnap->getStatusCode());

        $emptySnap = $this->post('/admin/config/rollback', $cookie, [
            '_csrf' => $csrf,
            'snapshot_id' => '',
        ]);
        self::assertSame(422, $emptySnap->getStatusCode());
    }

    public function testConfigImportDryRunAndLiveApplyFromSyncStorage(): void
    {
        $this->setConfig('app.settings', ['name' => 'Old Site']);
        $this->setConfig('site.obsolete', ['flag' => true]);

        // Populate sync storage with created, updated, and deleted differences
        $this->syncStorage->write('app.settings', ['name' => 'Imported Site']);
        $this->syncStorage->write('site.added', ['enabled' => true]);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Dry-run import shows exact created/updated/deleted diff without changing active storage
        $dryRunImport = $this->post('/admin/config/import', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'delete_missing' => '1',
            'reason' => 'Sync release import',
        ]);
        self::assertSame(200, $dryRunImport->getStatusCode());
        $dryRunHtml = (string) $dryRunImport->getBody();
        self::assertStringContainsString('Dry-Run Preview — Import from Sync Storage', $dryRunHtml);
        self::assertStringContainsString('Created: 1', $dryRunHtml);
        self::assertStringContainsString('Updated: 1', $dryRunHtml);
        self::assertStringContainsString('Deleted: 1', $dryRunHtml);
        self::assertStringContainsString('site.added', $dryRunHtml);
        self::assertStringContainsString('app.settings', $dryRunHtml);
        self::assertStringContainsString('site.obsolete', $dryRunHtml);
        self::assertStringContainsString('Apply Import Live', $dryRunHtml);

        // Active storage remains untouched after dry-run
        self::assertSame('Old Site', $this->getConfig('app.settings')['name'] ?? null);
        self::assertNull($this->getConfig('site.added'));
        self::assertNotNull($this->getConfig('site.obsolete'));

        // 2. Live import applies all created/updated/deleted changes atomically
        $liveImport = $this->postUrlEncoded('/admin/config/import', $cookie, [
            '_csrf' => $csrf,
            'delete_missing' => '1',
            'reason' => 'Sync release import',
        ]);
        self::assertSame(302, $liveImport->getStatusCode());
        self::assertSame('/admin/config?status=imported', $liveImport->getHeaderLine('Location'));

        self::assertSame('Imported Site', $this->getConfig('app.settings')['name'] ?? null);
        self::assertSame(['enabled' => true], $this->getConfig('site.added'));
        self::assertNull($this->getConfig('site.obsolete'));

        $afterImport = $this->get('/admin/config?status=imported', $cookie);
        self::assertSame(200, $afterImport->getStatusCode());
        self::assertStringContainsString('Configuration imported from sync storage successfully.', (string) $afterImport->getBody());
        self::assertStringContainsString('In Sync', (string) $afterImport->getBody());
    }

    public function testConfigUiDegradesGracefullyWhenNoSyncStorageIsConfigured(): void
    {
        $this->bootKernelWithSyncStorage(null);
        $this->setConfig('app.settings', ['name' => 'No Sync Site']);
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        $indexResp = $this->get('/admin/config', $cookie);
        self::assertSame(200, $indexResp->getStatusCode());
        $html = (string) $indexResp->getBody();
        self::assertStringContainsString('Not configured', $html);
        self::assertStringContainsString('No sync storage configured', $html);
        self::assertStringContainsString('app.settings', $html);

        // Attempting import without sync storage returns 422 cleanly
        $importResp = $this->post('/admin/config/import', $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(422, $importResp->getStatusCode());
        self::assertStringContainsString('No sync storage configured', (string) $importResp->getBody());

        // Attempting export without sync storage also returns 422 instead of a misleading success redirect
        $exportResp = $this->post('/admin/config/export', $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(422, $exportResp->getStatusCode());
        self::assertStringContainsString('No sync storage configured for export.', (string) $exportResp->getBody());

        $exportDryRunResp = $this->post('/admin/config/export', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
        ]);
        self::assertSame(422, $exportDryRunResp->getStatusCode());
        self::assertStringContainsString('No sync storage configured for export.', (string) $exportDryRunResp->getBody());
    }

    public function testUnauthorizedUsersReceive403AndCsrfIsEnforcedOnAllMutatingPosts(): void
    {
        $this->setConfig('app.settings', ['name' => 'Protected']);
        $this->setConfig('app.settings', ['name' => 'Protected v2']);
        $snapshotId = $this->listSnapshots()[0]['id'];

        // 1. User with schema.read + config.read ONLY (lacking schema.modify, config.export, config.import)
        [$readOnlyCookie, $readOnlyCsrf] = $this->login('readonly_user', 'readonly-password');

        self::assertSame(200, $this->get('/admin/schema', $readOnlyCookie)->getStatusCode());
        self::assertSame(200, $this->get('/admin/config', $readOnlyCookie)->getStatusCode());
        self::assertSame(200, $this->get('/admin/config/view/app.settings', $readOnlyCookie)->getStatusCode());

        $forbiddenPosts = [
            ['/admin/schema/entity-types', ['id' => 'blog', 'label' => 'Blog']],
            ['/admin/schema/bundles', ['entity_type' => 'blog', 'id' => 'post', 'label' => 'Post']],
            ['/admin/schema/field-storages', ['entity_type' => 'blog', 'name' => 'title', 'type' => 'string']],
            ['/admin/schema/field-instances', ['entity_type' => 'blog', 'bundle' => 'post', 'field_name' => 'title', 'label' => 'Title']],
            ['/admin/config/export', ['delete_extra' => '1']],
            ['/admin/config/import', ['delete_missing' => '1']],
            ['/admin/config/rollback', ['snapshot_id' => $snapshotId]],
        ];

        foreach ($forbiddenPosts as [$path, $payload]) {
            $resp = $this->post($path, $readOnlyCookie, array_merge(['_csrf' => $readOnlyCsrf], $payload));
            self::assertSame(403, $resp->getStatusCode(), sprintf('Expected 403 for unauthorized POST %s', $path));
            self::assertSecurityHeadersPresent($resp);
            self::assertStringContainsString('Permission Denied', (string) $resp->getBody());
        }

        // 2. User with zero schema/config permissions gets 403 on GET routes too
        [$noPermCookie] = $this->login('noperm_user', 'noperm-password');
        self::assertSame(403, $this->get('/admin/schema', $noPermCookie)->getStatusCode());
        self::assertSame(403, $this->get('/admin/config', $noPermCookie)->getStatusCode());
        self::assertSame(403, $this->get('/admin/config/view/app.settings', $noPermCookie)->getStatusCode());

        // 3. Even super-admin receives 403 when _csrf is missing on every mutating POST
        [$adminCookie] = $this->login('admin', 'admin-password');
        foreach ($forbiddenPosts as [$path, $payload]) {
            $missingCsrfResp = $this->post($path, $adminCookie, $payload);
            self::assertSame(403, $missingCsrfResp->getStatusCode(), sprintf('Expected 403 for missing CSRF on POST %s', $path));
            self::assertSecurityHeadersPresent($missingCsrfResp);
        }
    }

    public function testCustomFieldTypeFromRegistryAppearsInSchemaDropdown(): void
    {
        $registry = $this->kernel->container()->get(FieldTypeRegistry::class);
        self::assertInstanceOf(FieldTypeRegistry::class, $registry);
        $registry->register(new readonly class extends AbstractFieldType {
            public function type(): string
            {
                return 'color_hex';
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
        });

        [$cookie] = $this->login('admin', 'admin-password');
        $resp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $resp->getStatusCode());
        $html = (string) $resp->getBody();
        self::assertStringContainsString('value="color_hex"', $html);
        self::assertStringContainsString('Color Hex (color_hex)', $html);
    }

    public function testControllersRejectRequestsWithoutAuthenticatedActor(): void
    {
        $schemaController = $this->kernel->container()->get(SchemaAdminController::class);
        self::assertInstanceOf(SchemaAdminController::class, $schemaController);

        try {
            $schemaController->index($this->psr17->createServerRequest('GET', 'http://localhost/admin/schema'));
            self::fail('Expected UserException for SchemaAdminController without actor.');
        } catch (UserException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }

        $configController = $this->kernel->container()->get(ConfigAdminController::class);
        self::assertInstanceOf(ConfigAdminController::class, $configController);

        try {
            $configController->index($this->psr17->createServerRequest('GET', 'http://localhost/admin/config'));
            self::fail('Expected UserException for ConfigAdminController without actor.');
        } catch (UserException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }
    }

    public function testConfigSnapshotsDisplayResolvedHumanAndAgentLabels(): void
    {
        $now = new DateTimeImmutable('2026-11-25T10:00:00Z', new DateTimeZone('UTC'));
        $tokenRepo = $this->kernel->container()->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokenRepo);

        $tokenRepo->save(new AgentToken(
            id: 'tok_config_bot',
            name: 'config-sync-bot',
            tokenPrefix: 'phm_agent_cfgs',
            scopes: ['config.read', 'config.write', 'config.import'],
            onBehalfOf: 'user_admin',
            expiresAt: null,
            revokedAt: null,
            lastUsedAt: null,
            createdAt: $now,
            tokenHash: hash('sha256', 'phm_agent_config_bot_dummy_secret'),
        ));

        // Mutation 1 by human admin -> creates snapshot attributed to user_admin
        $this->setConfig('app.settings', ['name' => 'Initial Site'], 'Initial setup');
        $this->setConfig('app.settings', ['name' => 'Human Updated Site'], 'Human snapshot');

        // Mutation 2 by AI agent token -> creates snapshot attributed to tok_config_bot
        $agentCtx = new ExecutionContext(
            actor: new AuthenticatedActor(
                id: 'tok_config_bot',
                type: ActorType::Agent,
                scopes: ['config.write'],
                onBehalfOf: 'user_admin',
                displayName: 'config-sync-bot',
            ),
            correlationId: 'agent-config-1',
        );
        $this->operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'app.settings',
                'data' => ['name' => 'Agent Updated Site'],
                'reason' => 'Agent snapshot',
            ],
            context: $agentCtx,
        ));

        [$cookie] = $this->login('admin', 'admin-password');
        $resp = $this->get('/admin/config', $cookie);
        self::assertSame(200, $resp->getStatusCode());
        $html = (string) $resp->getBody();

        self::assertStringContainsString('<span title="user_admin">admin</span>', $html);
        self::assertStringContainsString('<span title="tok_config_bot">config-sync-bot</span>', $html);
        self::assertStringNotContainsString('<td><code>user_admin</code></td>', $html);
        self::assertStringNotContainsString('<td><code>tok_config_bot</code></td>', $html);
    }

    public function testSchemaBuilderFieldWeightsDryRunLiveUpdateValidationAndOrderedTable(): void
    {
        $ctx = $this->systemContext();
        $this->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $this->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'weighted',
            'label' => 'Weighted',
        ], $ctx));

        foreach (['body', 'tags', 'summary', 'title'] as $name) {
            $this->operationBus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $name,
                'type' => $name === 'body' ? 'text' : 'string',
                'cardinality' => 1,
            ], $ctx));
        }

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET /admin/schema renders Weight numeric input defaulting to 0
        $initialResp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $initialResp->getStatusCode());
        $initialHtml = (string) $initialResp->getBody();
        self::assertMatchesRegularExpression('/id="fi_weight"[^>]*type="number"[^>]*name="weight"[^>]*value="0"/', $initialHtml);

        // 2. Dry-run field_instance.attach with weight = -10 passes weight:-10, preserves confirm hidden field, and does not mutate
        $dryRunResp = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'weighted',
            'field_name' => 'title',
            'label' => 'Title',
            'weight' => '-10',
            'required' => '1',
            'api_visible' => '1',
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunHtml = (string) $dryRunResp->getBody();
        self::assertStringContainsString('Dry-Run Preview — Attach Field Instance', $dryRunHtml);
        self::assertStringContainsString('field.instance.content.weighted.title', $dryRunHtml);
        self::assertStringContainsString('&quot;weight&quot;: -10', $dryRunHtml);
        self::assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*name="weight"[^>]*value="-10"/', $dryRunHtml);
        self::assertMatchesRegularExpression('/id="fi_weight"[^>]*name="weight"[^>]*value="-10"/', $dryRunHtml);
        self::assertSame([], $this->listConfigNames('field.instance.'));

        // 3. Live attach fields intentionally out of order (body=10, tags=0, summary omitted->0, title=-10)
        $liveBody = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'weighted',
            'field_name' => 'body',
            'label' => 'Body',
            'weight' => '10',
        ]);
        self::assertSame(302, $liveBody->getStatusCode());

        $liveTags = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'weighted',
            'field_name' => 'tags',
            'label' => 'Tags',
            'weight' => '0',
        ]);
        self::assertSame(302, $liveTags->getStatusCode());

        $liveSummary = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'weighted',
            'field_name' => 'summary',
            'label' => 'Summary',
        ]);
        self::assertSame(302, $liveSummary->getStatusCode());

        $liveTitle = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'weighted',
            'field_name' => 'title',
            'label' => 'Title',
            'weight' => '-10',
            'required' => '1',
        ]);
        self::assertSame(302, $liveTitle->getStatusCode());

        // 4. Verify persisted weights in active config and compiled schema
        $titleCfg = $this->getConfig('field.instance.content.weighted.title');
        self::assertSame(-10, $titleCfg['weight'] ?? null);
        $summaryCfg = $this->getConfig('field.instance.content.weighted.summary');
        self::assertSame(0, $summaryCfg['weight'] ?? null);
        $bodyCfg = $this->getConfig('field.instance.content.weighted.body');
        self::assertSame(10, $bodyCfg['weight'] ?? null);

        // 5. Updating title with empty weight preserves existing weight (-10) via field_instance.attach
        $updateTitlePreserveWeight = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'weighted',
            'field_name' => 'title',
            'label' => 'Headline',
            'weight' => '',
            'required' => '1',
        ]);
        self::assertSame(302, $updateTitlePreserveWeight->getStatusCode());
        $updatedTitleCfg = $this->getConfig('field.instance.content.weighted.title');
        self::assertSame(-10, $updatedTitleCfg['weight'] ?? null);
        self::assertSame('Headline', $updatedTitleCfg['label'] ?? null);

        // 6. GET /admin/schema renders Weight column and rows ordered: title (-10) -> summary (0) -> tags (0) -> body (10)
        $schemaResp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $schemaResp->getStatusCode());
        $schemaHtml = (string) $schemaResp->getBody();
        self::assertStringContainsString('<th>Weight</th>', $schemaHtml);
        self::assertMatchesRegularExpression(
            '/<td><code>title<\/code><\/td>\s*<td>Headline<\/td>\s*<td><code>string<\/code><\/td>.*?name="weights\[title\]"\s*value="-10".*?'
            . '<td><code>summary<\/code><\/td>\s*<td>Summary<\/td>\s*<td><code>string<\/code><\/td>.*?name="weights\[summary\]"\s*value="0".*?'
            . '<td><code>tags<\/code><\/td>\s*<td>Tags<\/td>\s*<td><code>string<\/code><\/td>.*?name="weights\[tags\]"\s*value="0".*?'
            . '<td><code>body<\/code><\/td>\s*<td>Body<\/td>\s*<td><code>text<\/code><\/td>.*?name="weights\[body\]"\s*value="10"/s',
            $schemaHtml,
        );

        // 7. Schema reader (schema.read only, without config.read) also renders weights and exact order from x-phrame-weight
        [$schemaReaderCookie] = $this->login('schema_reader', 'reader-password');
        $readerResp = $this->get('/admin/schema', $schemaReaderCookie);
        self::assertSame(200, $readerResp->getStatusCode());
        $readerHtml = (string) $readerResp->getBody();
        self::assertStringContainsString('<th>Weight</th>', $readerHtml);
        self::assertMatchesRegularExpression(
            '/<td><code>title<\/code><\/td>.*?name="weights\[title\]"\s*value="-10".*?'
            . '<td><code>summary<\/code><\/td>.*?name="weights\[summary\]"\s*value="0".*?'
            . '<td><code>tags<\/code><\/td>.*?name="weights\[tags\]"\s*value="0".*?'
            . '<td><code>body<\/code><\/td>.*?name="weights\[body\]"\s*value="10"/s',
            $readerHtml,
        );

        // 8. Invalid non-integer weights return 422 and preserve escaped value
        foreach (['abc', '1.5'] as $badWeight) {
            $badResp = $this->post('/admin/schema/field-instances', $cookie, [
                '_csrf' => $csrf,
                'entity_type' => 'content',
                'bundle' => 'weighted',
                'field_name' => 'title',
                'label' => 'Title',
                'weight' => $badWeight,
            ]);
            self::assertSame(422, $badResp->getStatusCode());
            $badHtml = (string) $badResp->getBody();
            self::assertStringContainsString('Weight must be an integer', $badHtml);
            self::assertMatchesRegularExpression(
                '/id="fi_weight"[^>]*value="' . preg_quote($badWeight, '/') . '"/',
                $badHtml,
            );
        }

        // 9. SchemaAdminController still sorts fields deterministically and falls back to config weight/0
        //    even if a schema alter listener scrambles property order or removes x-phrame-weight
        $listeners = $this->kernel->container()->get(ListenerProvider::class);
        self::assertInstanceOf(ListenerProvider::class, $listeners);
        $listeners->addListener(
            BundleSchemaAlterEvent::class,
            static function (BundleSchemaAlterEvent $event): void {
                if (!isset($event->schema['properties']) || !is_array($event->schema['properties'])) {
                    return;
                }

                $props = $event->schema['properties'];
                // Strip x-phrame-weight from title so controller falls back to config weight (-10) or 0 (reader)
                if (isset($props['title']) && is_array($props['title'])) {
                    unset($props['title']['x-phrame-weight']);
                }
                // Reverse property insertion order to prove controller sorts independently
                $event->schema['properties'] = array_reverse($props, true);
            },
        );

        // Admin (with config.read) falls back to config weight (-10) for title and keeps sorted order
        $alteredAdminResp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $alteredAdminResp->getStatusCode());
        self::assertMatchesRegularExpression(
            '/<td><code>title<\/code><\/td>.*?name="weights\[title\]"\s*value="-10".*?'
            . '<td><code>summary<\/code><\/td>.*?name="weights\[summary\]"\s*value="0".*?'
            . '<td><code>tags<\/code><\/td>.*?name="weights\[tags\]"\s*value="0".*?'
            . '<td><code>body<\/code><\/td>.*?name="weights\[body\]"\s*value="10"/s',
            (string) $alteredAdminResp->getBody(),
        );

        // Schema reader (no config.read) falls back to 0 for title -> alphabetical among 0-weight fields (summary, tags, title) then body (10)
        $alteredReaderResp = $this->get('/admin/schema', $schemaReaderCookie);
        self::assertSame(200, $alteredReaderResp->getStatusCode());
        self::assertMatchesRegularExpression(
            '/<td><code>summary<\/code><\/td>.*?name="weights\[summary\]"\s*value="0".*?'
            . '<td><code>tags<\/code><\/td>.*?name="weights\[tags\]"\s*value="0".*?'
            . '<td><code>title<\/code><\/td>.*?name="weights\[title\]"\s*value="0".*?'
            . '<td><code>body<\/code><\/td>.*?name="weights\[body\]"\s*value="10"/s',
            (string) $alteredReaderResp->getBody(),
        );
    }

    private function bootKernelWithSyncStorage(?InMemoryConfigStorage $syncStorage): void
    {
        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(syncStorage: $syncStorage),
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

    private function seedUsersAndRoles(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z', new DateTimeZone('UTC'));

        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_readonly', name: 'readonly', label: 'Read Only', permissions: ['schema.read', 'config.read']));
        $roles->save(new Role(id: 'role_schema_only', name: 'schema_only', label: 'Schema Reader Only', permissions: ['schema.read']));
        $roles->save(new Role(id: 'role_noperm', name: 'noperm', label: 'No Permissions', permissions: []));

        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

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
            id: 'user_readonly',
            username: 'readonly_user',
            email: 'readonly@example.test',
            active: true,
            roleIds: ['role_readonly'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('readonly-password'),
        ));

        $users->save(new User(
            id: 'user_schema_reader',
            username: 'schema_reader',
            email: 'schema@example.test',
            active: true,
            roleIds: ['role_schema_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('reader-password'),
        ));

        $users->save(new User(
            id: 'user_noperm',
            username: 'noperm_user',
            email: 'noperm@example.test',
            active: true,
            roleIds: ['role_noperm'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('noperm-password'),
        ));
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
        $request = $this->psr17
            ->createServerRequest('GET', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]);

        return $this->httpKernel->handle($request);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, string $sessionToken, array $body): ResponseInterface
    {
        $request = $this->psr17
            ->createServerRequest('POST', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken])
            ->withParsedBody($body);

        return $this->httpKernel->handle($request);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postUrlEncoded(string $path, string $sessionToken, array $body): ResponseInterface
    {
        $request = $this->psr17
            ->createServerRequest('POST', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->psr17->createStream(http_build_query($body)));

        if (is_string($body['_csrf'] ?? null) && $body['_csrf'] !== '') {
            $request = $request->withHeader('X-CSRF-Token', $body['_csrf']);
        }

        return $this->httpKernel->handle($request);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function setConfig(string $name, array $data, ?string $reason = null): void
    {
        $input = ['name' => $name, 'data' => $data];
        if ($reason !== null) {
            $input['reason'] = $reason;
        }

        $this->operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: $input,
            context: $this->systemContext(),
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getConfig(string $name): ?array
    {
        $result = $this->operationBus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => $name],
            context: $this->systemContext(),
        ));

        if (($result->data['exists'] ?? false) !== true || !is_array($result->data['data'] ?? null)) {
            return null;
        }

        $normalized = [];
        foreach ($result->data['data'] as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function listConfigNames(string $prefix): array
    {
        $result = $this->operationBus->execute(new OperationRequest(
            operation: 'config.list',
            input: ['prefix' => $prefix],
            context: $this->systemContext(),
        ));

        $names = is_array($result->data['names'] ?? null) ? $result->data['names'] : [];
        $list = [];
        foreach ($names as $name) {
            if (is_string($name)) {
                $list[] = $name;
            }
        }

        return $list;
    }

    /**
     * @return list<array{id: string, reason: string}>
     */
    private function listSnapshots(): array
    {
        $result = $this->operationBus->execute(new OperationRequest(
            operation: 'config.snapshots',
            input: ['limit' => 50],
            context: $this->systemContext(),
        ));

        $raw = is_array($result->data['snapshots'] ?? null) ? $result->data['snapshots'] : [];
        $snapshots = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $snapshots[] = [
                'id' => is_string($item['id'] ?? null) ? $item['id'] : '',
                'reason' => is_string($item['reason'] ?? null) ? $item['reason'] : '',
            ];
        }

        return $snapshots;
    }

    public function testSchemaBuilderCreatesAndAttachesUrlEmailAndColorFields(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
        ])->getStatusCode());

        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'brand',
            'label' => 'Brand',
        ])->getStatusCode());

        $storages = [
            ['name' => 'website', 'type' => 'url', 'cardinality' => '1', 'settings_json' => '{"maxLength": 200}'],
            ['name' => 'contact_email', 'type' => 'email', 'cardinality' => '1', 'settings_json' => '{"maxLength": 120}'],
            ['name' => 'accent_color', 'type' => 'color', 'cardinality' => '1', 'settings_json' => ''],
        ];

        foreach ($storages as $storage) {
            $resp = $this->post('/admin/schema/field-storages', $cookie, [
                '_csrf' => $csrf,
                'entity_type' => 'content',
                'name' => $storage['name'],
                'type' => $storage['type'],
                'cardinality' => $storage['cardinality'],
                'settings_json' => $storage['settings_json'],
            ]);
            self::assertSame(302, $resp->getStatusCode());
            self::assertSame('/admin/schema?status=field_storage_created', $resp->getHeaderLine('Location'));
        }

        $instances = [
            ['field_name' => 'website', 'label' => 'Website', 'required' => '1', 'constraints_json' => '{"minLength": 10}'],
            ['field_name' => 'contact_email', 'label' => 'Contact Email', 'required' => '0', 'constraints_json' => '{"minLength": 5}'],
            ['field_name' => 'accent_color', 'label' => 'Accent Color', 'required' => '0', 'constraints_json' => ''],
        ];

        foreach ($instances as $instance) {
            $resp = $this->post('/admin/schema/field-instances', $cookie, [
                '_csrf' => $csrf,
                'entity_type' => 'content',
                'bundle' => 'brand',
                'field_name' => $instance['field_name'],
                'label' => $instance['label'],
                'required' => $instance['required'],
                'api_visible' => '1',
                'constraints_json' => $instance['constraints_json'],
            ]);
            self::assertSame(302, $resp->getStatusCode());
            self::assertSame('/admin/schema?status=field_instance_attached', $resp->getHeaderLine('Location'));
        }

        $schemaResp = $this->get('/admin/schema', $cookie);
        self::assertSame(200, $schemaResp->getStatusCode());
        $schemaHtml = (string) $schemaResp->getBody();

        self::assertStringContainsString('<code>url</code>', $schemaHtml);
        self::assertStringContainsString('<code>email</code>', $schemaHtml);
        self::assertStringContainsString('<code>color</code>', $schemaHtml);
        self::assertStringContainsString('&quot;format&quot;: &quot;uri&quot;', $schemaHtml);
        self::assertStringContainsString('&quot;format&quot;: &quot;email&quot;', $schemaHtml);
        self::assertStringContainsString('&quot;pattern&quot;: &quot;^#[0-9a-fA-F]{6}$&quot;', $schemaHtml);
    }

    public function testSchemaBuilderEditPrefillGuidedConstraintsReorderAndOneStepAddField(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // Create two entity types (content + taxonomy) and bundles so selects and entity_reference targets exist
        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
            'description' => 'Editorial content',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'taxonomy',
            'label' => 'Taxonomy',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
            'default_state' => 'draft',
            'label_template' => '{title}',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'news',
            'label' => 'News',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'taxonomy',
            'id' => 'category',
            'label' => 'Category',
        ])->getStatusCode());

        // 1. 1-Step "+ Add Field" (Dry-Run via schema.apply) leaves field storage & instance uncreated
        $dryRunAdd = $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => '1',
            'label' => 'Headline',
            'description' => 'Primary headline',
            'weight' => '10',
            'required' => '1',
            'api_visible' => '1',
            'guided_max_length' => '160',
            'guided_allowed_values' => "Breaking\nFeature",
        ]);
        self::assertSame(200, $dryRunAdd->getStatusCode());
        $dryRunAddHtml = (string) $dryRunAdd->getBody();
        self::assertStringContainsString('Dry-Run Preview — Add Field &quot;title&quot; to content.article', $dryRunAddHtml);
        self::assertStringContainsString('Create &amp; Attach Field Live', $dryRunAddHtml);
        self::assertStringContainsString('Created: 2', $dryRunAddHtml);
        self::assertStringContainsString('field.storage.content.title', $dryRunAddHtml);
        self::assertStringContainsString('field.instance.content.article.title', $dryRunAddHtml);
        self::assertStringNotContainsString('No configuration differences detected.', $dryRunAddHtml);
        self::assertSame([], $this->listConfigNames('field.storage.'));
        self::assertSame([], $this->listConfigNames('field.instance.'));

        // 2. Live 1-Step "+ Add Field" creates storage + attaches instance atomically via schema.apply
        $liveAddTitle = $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => '1',
            'label' => 'Headline',
            'description' => 'Primary headline',
            'weight' => '10',
            'required' => '1',
            'api_visible' => '1',
            'guided_max_length' => '160',
            'guided_allowed_values' => "Breaking\nFeature",
        ]);
        self::assertSame(302, $liveAddTitle->getStatusCode());
        self::assertSame('/admin/schema?status=bundle_field_added', $liveAddTitle->getHeaderLine('Location'));

        // Add markdown text field, integer rating field, and entity_reference category field via 1-step Add Field
        self::assertSame(302, $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'body',
            'type' => 'text',
            'cardinality' => '1',
            'label' => 'Body',
            'weight' => '20',
            'guided_text_format' => 'markdown',
        ])->getStatusCode());

        self::assertSame(302, $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'rating',
            'type' => 'integer',
            'cardinality' => '1',
            'label' => 'Rating',
            'weight' => '30',
            'guided_min' => '1',
            'guided_max' => '5',
        ])->getStatusCode());

        self::assertSame(302, $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'category_ref',
            'type' => 'entity_reference',
            'cardinality' => '1',
            'label' => 'Category',
            'weight' => '40',
            'guided_target_entity_type' => 'taxonomy',
            'guided_target_bundles' => 'category',
        ])->getStatusCode());

        // 3. 1-Step "+ Add Field" Reuse mode attaches existing `title` storage to `content.news`
        $dryRunReuse = $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'news',
            'mode' => 'reuse',
            'existing_field_name' => 'title',
            'label' => 'News Title',
            'weight' => '5',
            'required' => '1',
        ]);
        self::assertSame(200, $dryRunReuse->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Reuse Field &quot;title&quot; on content.news', (string) $dryRunReuse->getBody());

        $liveReuse = $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'news',
            'mode' => 'reuse',
            'existing_field_name' => 'title',
            'label' => 'News Title',
            'weight' => '5',
            'required' => '1',
        ]);
        self::assertSame(302, $liveReuse->getStatusCode());
        self::assertSame('/admin/schema?status=bundle_field_added', $liveReuse->getHeaderLine('Location'));

        // Verify guided constraints were serialized into compiled JSON Schema & dropdown selects are rendered
        $schemaPage = $this->get('/admin/schema?status=bundle_field_added', $cookie);
        self::assertSame(200, $schemaPage->getStatusCode());
        $schemaHtml = (string) $schemaPage->getBody();
        self::assertStringContainsString('Field added to bundle successfully.', $schemaHtml);
        self::assertStringContainsString('&quot;maxLength&quot;: 160', $schemaHtml);
        self::assertStringContainsString('&quot;Breaking&quot;', $schemaHtml);
        self::assertStringContainsString('&quot;format&quot;: &quot;markdown&quot;', $schemaHtml);
        self::assertStringContainsString('&quot;minimum&quot;: 1', $schemaHtml);
        self::assertStringContainsString('&quot;maximum&quot;: 5', $schemaHtml);
        self::assertStringContainsString('&quot;x-target-entity-type&quot;: &quot;taxonomy&quot;', $schemaHtml);
        self::assertStringContainsString('&quot;x-target-bundles&quot;:', $schemaHtml);
        self::assertStringContainsString('<select class="form-select" id="bundle_entity_type" name="entity_type"', $schemaHtml);
        self::assertStringContainsString('<select class="form-select" id="fi_bundle" name="bundle"', $schemaHtml);
        self::assertStringContainsString('Advanced / Manual Schema Forms', $schemaHtml);

        // 4. Edit prefill triggers for Entity Type, Bundle, Field Storage, and Field Instance
        $editEtHtml = (string) $this->get('/admin/schema?edit_entity_type=content', $cookie)->getBody();
        self::assertStringContainsString('Editing <strong>Entity Type &quot;Content&quot; (content)</strong>', $editEtHtml);
        self::assertStringContainsString('value="Editorial content"', $editEtHtml);

        $editBundleHtml = (string) $this->get('/admin/schema?edit_bundle=content.article', $cookie)->getBody();
        self::assertStringContainsString('Editing <strong>Bundle &quot;Article&quot; (content.article)</strong>', $editBundleHtml);
        self::assertStringContainsString('value="{title}"', $editBundleHtml);

        $editStorageHtml = (string) $this->get('/admin/schema?edit_field_storage=content.body', $cookie)->getBody();
        self::assertStringContainsString('Editing <strong>Field Storage &quot;content.body&quot;</strong>', $editStorageHtml);
        self::assertStringContainsString('value="markdown" selected', $editStorageHtml);

        $editInstanceHtml = (string) $this->get('/admin/schema?edit_field_instance=content.article.title', $cookie)->getBody();
        self::assertStringContainsString('Editing <strong>Field Instance &quot;Headline&quot; (content.article.title)</strong>', $editInstanceHtml);
        self::assertStringContainsString('value="160"', $editInstanceHtml);
        self::assertStringContainsString("Breaking\nFeature", $editInstanceHtml);

        // Clearing guided constraints when editing preserves non-guided Advanced JSON constraints (F2 regression)
        self::assertSame(302, $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Headline',
            'description' => 'Primary headline',
            'weight' => '10',
            'required' => '1',
            'api_visible' => '1',
            'guided_field_type' => 'string',
            'guided_max_length' => '160',
            'guided_allowed_values' => "Breaking\nFeature",
            'constraints_json' => '{"minLength": 3}',
        ])->getStatusCode());

        $editWithNonGuidedHtml = (string) $this->get('/admin/schema?edit_field_instance=content.article.title', $cookie)->getBody();
        self::assertMatchesRegularExpression('/id="fi_constraints_json"[^>]*>\{\s*&quot;minLength&quot;: 3\s*\}<\/textarea>/s', $editWithNonGuidedHtml);

        // Submit edit clearing guided maxLength & enum while keeping non-guided minLength
        self::assertSame(302, $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Headline',
            'description' => 'Primary headline',
            'weight' => '10',
            'required' => '1',
            'api_visible' => '1',
            'guided_field_type' => 'string',
            'guided_max_length' => '',
            'guided_allowed_values' => '',
            'constraints_json' => '{"minLength": 3}',
        ])->getStatusCode());
        $titleCfgAfterClear = $this->getConfig('field.instance.content.article.title');
        self::assertSame(['minLength' => 3], $titleCfgAfterClear['constraints'] ?? null);

        // 5. Inline Field Weight Reordering: Dry-Run preview leaves order unchanged, Live reorder updates weights
        $dryRunReorder = $this->post('/admin/schema/field-order', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'article',
            'weights' => [
                'body' => '0',
                'title' => '25',
                'rating' => '30',
                'category_ref' => '40',
            ],
        ]);
        self::assertSame(200, $dryRunReorder->getStatusCode());
        $dryRunReorderHtml = (string) $dryRunReorder->getBody();
        self::assertStringContainsString('Dry-Run Preview — Reorder Fields (content.article)', $dryRunReorderHtml);
        self::assertStringContainsString('Save Field Order Live', $dryRunReorderHtml);

        $liveReorder = $this->post('/admin/schema/field-order', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'weights' => [
                'body' => '0',
                'title' => '25',
                'rating' => '30',
                'category_ref' => '40',
            ],
        ]);
        self::assertSame(302, $liveReorder->getStatusCode());
        self::assertSame('/admin/schema?status=field_order_saved', $liveReorder->getHeaderLine('Location'));

        $afterReorderHtml = (string) $this->get('/admin/schema?status=field_order_saved', $cookie)->getBody();
        self::assertStringContainsString('Bundle field order saved successfully.', $afterReorderHtml);
        // Body (weight 0) now appears before Headline/title (weight 25) in the article field table
        $bodyRowPos = strpos($afterReorderHtml, 'name="weights[body]"');
        $titleRowPos = strpos($afterReorderHtml, 'name="weights[title]"');
        self::assertNotFalse($bodyRowPos);
        self::assertNotFalse($titleRowPos);
        self::assertLessThan($titleRowPos, $bodyRowPos);

        // Re-submitting identical weights redirects with field_order_unchanged
        $unchangedReorder = $this->post('/admin/schema/field-order', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'weights' => [
                'body' => '0',
                'title' => '25',
                'rating' => '30',
                'category_ref' => '40',
            ],
        ]);
        self::assertSame(302, $unchangedReorder->getStatusCode());
        self::assertSame('/admin/schema?status=field_order_unchanged', $unchangedReorder->getHeaderLine('Location'));

        // Non-integer weight returns 422; schema_reader receives 403
        $badWeight = $this->post('/admin/schema/field-order', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'weights' => ['body' => 'abc'],
        ]);
        self::assertSame(422, $badWeight->getStatusCode());
        self::assertStringContainsString('must be an integer', (string) $badWeight->getBody());

        [$readerCookie, $readerCsrf] = $this->login('schema_reader', 'reader-password');
        $forbiddenReorder = $this->post('/admin/schema/field-order', $readerCookie, [
            '_csrf' => $readerCsrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'weights' => ['body' => '50'],
        ]);
        self::assertSame(403, $forbiddenReorder->getStatusCode());

        // Even a no-op reorder POST is rejected with 403 for actors lacking schema.modify (F6)
        $forbiddenNoOpReorder = $this->post('/admin/schema/field-order', $readerCookie, [
            '_csrf' => $readerCsrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'weights' => ['body' => '0'],
        ]);
        self::assertSame(403, $forbiddenNoOpReorder->getStatusCode());
    }

    public function testReorderPreservesDefaultValueConstraintsVisibilityAndBlocksIncompleteMetadata(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'memo',
            'label' => 'Memo',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'secret_code',
            'type' => 'string',
            'cardinality' => '1',
        ])->getStatusCode());

        // Attach field with default_value, constraints, and api_visible=false directly via OperationBus
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'memo',
                'field_name' => 'secret_code',
                'label' => 'Secret Code',
                'description' => 'Internal only',
                'weight' => 10,
                'required' => true,
                'default_value' => 'DEFAULT-CODE',
                'constraints' => ['minLength' => 4, 'maxLength' => 32],
                'api_visible' => false,
            ],
            context: $this->systemContext(),
        ));

        // 1. Admin reorder preserves defaultValue, constraints, and api_visible=false
        $reorderResp = $this->post('/admin/schema/field-order', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'weights' => ['secret_code' => '0'],
        ]);
        self::assertSame(302, $reorderResp->getStatusCode());
        self::assertSame('/admin/schema?status=field_order_saved', $reorderResp->getHeaderLine('Location'));

        $afterCfg = $this->getConfig('field.instance.content.memo.secret_code');
        self::assertSame(0, $afterCfg['weight'] ?? null);
        self::assertSame('DEFAULT-CODE', $afterCfg['default_value'] ?? null);
        self::assertSame(['maxLength' => 32, 'minLength' => 4], $afterCfg['constraints'] ?? null);
        self::assertFalse($afterCfg['api_visible'] ?? true);

        // 2. Actor with schema.read + schema.modify but WITHOUT config.read is refused (403) rather than silently wiping metadata
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        $roles->save(new Role(
            id: 'role_schema_only',
            name: 'schema_only',
            label: 'Schema Architect Without Config Read',
            permissions: ['schema.read', 'schema.modify'],
        ));
        $now = new DateTimeImmutable('2026-12-07T09:00:00Z', new DateTimeZone('UTC'));
        $users->save(new User(
            id: 'user_schema_only',
            username: 'schema_only',
            email: 'schema-only@example.test',
            active: true,
            roleIds: ['role_schema_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('schema-only-password'),
        ));

        [$schemaOnlyCookie, $schemaOnlyCsrf] = $this->login('schema_only', 'schema-only-password');
        $blockedResp = $this->post('/admin/schema/field-order', $schemaOnlyCookie, [
            '_csrf' => $schemaOnlyCsrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'weights' => ['secret_code' => '50'],
        ]);
        self::assertSame(403, $blockedResp->getStatusCode());
        self::assertStringContainsString('config.read', (string) $blockedResp->getBody());

        // Verify metadata was NOT touched
        $unchangedCfg = $this->getConfig('field.instance.content.memo.secret_code');
        self::assertSame(0, $unchangedCfg['weight'] ?? null);
        self::assertSame('DEFAULT-CODE', $unchangedCfg['default_value'] ?? null);
        self::assertSame(['maxLength' => 32, 'minLength' => 4], $unchangedCfg['constraints'] ?? null);
        self::assertFalse($unchangedCfg['api_visible'] ?? true);
    }

    public function testAttachFieldInstancePreservesExistingDefaultValueAndHandlesMissingConfigRead(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'memo',
            'label' => 'Memo',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'secret_code',
            'type' => 'string',
            'cardinality' => '1',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'priority',
            'type' => 'integer',
            'cardinality' => '1',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/field-storages', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'notes',
            'type' => 'string',
            'cardinality' => '1',
        ])->getStatusCode());

        // Seed existing field instances with non-null default_value (including falsy integer 0) via OperationBus
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'memo',
                'field_name' => 'secret_code',
                'label' => 'Secret Code',
                'description' => 'Original help text',
                'weight' => 10,
                'required' => true,
                'default_value' => 'DEFAULT-CODE',
                'constraints' => ['minLength' => 4, 'maxLength' => 32],
                'api_visible' => false,
            ],
            context: $this->systemContext(),
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'memo',
                'field_name' => 'priority',
                'label' => 'Priority',
                'weight' => 20,
                'default_value' => 0,
            ],
            context: $this->systemContext(),
        ));

        // 1. Dry-run edit of label/weight/constraints preserves existing default_value in diff and does not mutate stored config
        $dryRunResp = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'secret_code',
            'label' => 'Updated Secret Code',
            'description' => 'Updated help text',
            'weight' => '5',
            'required' => '1',
            'api_visible' => '0',
            'constraints_json' => '{"minLength":6,"maxLength":64}',
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunHtml = (string) $dryRunResp->getBody();
        self::assertStringContainsString('Dry-Run Preview', $dryRunHtml);
        self::assertStringContainsString('Updated Secret Code', $dryRunHtml);
        self::assertStringContainsString('DEFAULT-CODE', $dryRunHtml);

        $afterDryRunCfg = $this->getConfig('field.instance.content.memo.secret_code');
        self::assertSame('Secret Code', $afterDryRunCfg['label'] ?? null);
        self::assertSame(10, $afterDryRunCfg['weight'] ?? null);
        self::assertSame('DEFAULT-CODE', $afterDryRunCfg['default_value'] ?? null);

        // 2. Live save updates label/weight/constraints while preserving default_value unchanged
        $liveResp = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'secret_code',
            'label' => 'Updated Secret Code',
            'description' => 'Updated help text',
            'weight' => '5',
            'required' => '1',
            'api_visible' => '0',
            'constraints_json' => '{"minLength":6,"maxLength":64}',
        ]);
        self::assertSame(302, $liveResp->getStatusCode());
        self::assertSame('/admin/schema?status=field_instance_attached', $liveResp->getHeaderLine('Location'));

        $afterLiveCfg = $this->getConfig('field.instance.content.memo.secret_code');
        self::assertSame('Updated Secret Code', $afterLiveCfg['label'] ?? null);
        self::assertSame('Updated help text', $afterLiveCfg['description'] ?? null);
        self::assertSame(5, $afterLiveCfg['weight'] ?? null);
        self::assertSame(['maxLength' => 64, 'minLength' => 6], $afterLiveCfg['constraints'] ?? null);
        self::assertFalse($afterLiveCfg['api_visible'] ?? true);
        self::assertSame('DEFAULT-CODE', $afterLiveCfg['default_value'] ?? null);

        // Falsy non-null default_value (0) is also preserved
        $liveZeroResp = $this->post('/admin/schema/field-instances', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'priority',
            'label' => 'Sort Priority',
            'weight' => '15',
            'api_visible' => '1',
        ]);
        self::assertSame(302, $liveZeroResp->getStatusCode());
        $afterZeroCfg = $this->getConfig('field.instance.content.memo.priority');
        self::assertSame('Sort Priority', $afterZeroCfg['label'] ?? null);
        self::assertSame(15, $afterZeroCfg['weight'] ?? null);
        self::assertSame(0, $afterZeroCfg['default_value'] ?? null);

        // 3. Actor with schema.read + schema.modify but WITHOUT config.read fails gracefully (403) on edit without crashing or wiping default_value
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        $roles->save(new Role(
            id: 'role_schema_editor_no_cfg',
            name: 'schema_editor_no_cfg',
            label: 'Schema Editor Without Config Read',
            permissions: ['schema.read', 'schema.modify'],
        ));
        $roles->save(new Role(
            id: 'role_schema_modify_only',
            name: 'schema_modify_only',
            label: 'Schema Modify Only',
            permissions: ['schema.modify'],
        ));
        $now = new DateTimeImmutable('2026-12-12T07:00:00Z', new DateTimeZone('UTC'));
        $users->save(new User(
            id: 'user_schema_editor_no_cfg',
            username: 'schema_editor_no_cfg',
            email: 'schema-editor-no-cfg@example.test',
            active: true,
            roleIds: ['role_schema_editor_no_cfg'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('editor-password'),
        ));
        $users->save(new User(
            id: 'user_schema_modify_only',
            username: 'schema_modify_only',
            email: 'schema-modify-only@example.test',
            active: true,
            roleIds: ['role_schema_modify_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('modify-only-password'),
        ));

        [$noCfgCookie, $noCfgCsrf] = $this->login('schema_editor_no_cfg', 'editor-password');
        $blockedEdit = $this->post('/admin/schema/field-instances', $noCfgCookie, [
            '_csrf' => $noCfgCsrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'secret_code',
            'label' => 'Attempted Wipe',
            'weight' => '1',
            'api_visible' => '1',
        ]);
        self::assertSame(403, $blockedEdit->getStatusCode());
        self::assertStringContainsString('config.read', (string) $blockedEdit->getBody());

        // Stored config and default_value remain untouched
        $untouchedCfg = $this->getConfig('field.instance.content.memo.secret_code');
        self::assertSame('Updated Secret Code', $untouchedCfg['label'] ?? null);
        self::assertSame('DEFAULT-CODE', $untouchedCfg['default_value'] ?? null);

        // Attaching a brand-new field instance without config.read still succeeds when entity.schema confirms it does not exist yet
        $newAttachResp = $this->post('/admin/schema/field-instances', $noCfgCookie, [
            '_csrf' => $noCfgCsrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'notes',
            'label' => 'Notes',
            'weight' => '30',
            'api_visible' => '1',
        ]);
        self::assertSame(302, $newAttachResp->getStatusCode());
        self::assertSame('/admin/schema?status=field_instance_attached', $newAttachResp->getHeaderLine('Location'));
        $notesCfg = $this->getConfig('field.instance.content.memo.notes');
        self::assertSame('Notes', $notesCfg['label'] ?? null);

        // Actor lacking both config.read and schema.read also fails closed gracefully (403) without crashing
        [$modifyOnlyCookie, $modifyOnlyCsrf] = $this->login('schema_modify_only', 'modify-only-password');
        $blockedModifyOnly = $this->post('/admin/schema/field-instances', $modifyOnlyCookie, [
            '_csrf' => $modifyOnlyCsrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'secret_code',
            'label' => 'Should Be Blocked',
            'weight' => '2',
            'api_visible' => '1',
        ]);
        self::assertSame(403, $blockedModifyOnly->getStatusCode());
        self::assertStringContainsString('config.read', (string) $blockedModifyOnly->getBody());
        self::assertSame('DEFAULT-CODE', $this->getConfig('field.instance.content.memo.secret_code')['default_value'] ?? null);

        // Actor without schema.modify receives schema.modify 403 rather than config.read 403
        [$noPermCookie, $noPermCsrf] = $this->login('noperm_user', 'noperm-password');
        $blockedNoPerm = $this->post('/admin/schema/field-instances', $noPermCookie, [
            '_csrf' => $noPermCsrf,
            'entity_type' => 'content',
            'bundle' => 'memo',
            'field_name' => 'secret_code',
            'label' => 'Unauthorized',
        ]);
        self::assertSame(403, $blockedNoPerm->getStatusCode());
        self::assertStringContainsString('schema.modify', (string) $blockedNoPerm->getBody());

        // Invalid machine names fall through both resolveStorageFieldType() and
        // resolveExistingFieldInstanceDefaultValue() to field_instance.attach HTML form validation (422 text/html)
        $invalidFieldInstancePayloads = [
            'invalid entity_type' => [
                'entity_type' => 'INVALID NAME!',
                'bundle' => 'memo',
                'field_name' => 'secret_code',
                'label' => 'Invalid Entity Type',
            ],
            'invalid field_name' => [
                'entity_type' => 'content',
                'bundle' => 'memo',
                'field_name' => 'INVALID FIELD!',
                'label' => 'Invalid Field Name',
            ],
            'invalid bundle' => [
                'entity_type' => 'content',
                'bundle' => 'INVALID BUNDLE!',
                'field_name' => 'secret_code',
                'label' => 'Invalid Bundle',
            ],
        ];

        foreach ($invalidFieldInstancePayloads as $case => $payload) {
            $invalidResp = $this->post('/admin/schema/field-instances', $cookie, [
                '_csrf' => $csrf,
                ...$payload,
            ]);
            self::assertSame(422, $invalidResp->getStatusCode(), sprintf('Expected 422 for %s.', $case));
            self::assertStringContainsString(
                'text/html',
                $invalidResp->getHeaderLine('Content-Type'),
                sprintf('Expected HTML response (not problem+json) for %s.', $case),
            );
            self::assertSecurityHeadersPresent($invalidResp);
            $invalidHtml = (string) $invalidResp->getBody();
            self::assertStringContainsString(
                'Schema update failed',
                $invalidHtml,
                sprintf('Expected Schema Builder form error banner for %s.', $case),
            );
        }
    }

    public function testSchemaBuilderReorderUsesAtomicSchemaApplyWhenOperationSupportsWeight(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'title',
            'type' => 'string',
            'label' => 'Title',
        ])->getStatusCode());

        $existingRegistry = $this->kernel->container()->get(OperationRegistry::class);
        $responder = $this->kernel->container()->get(AdminResponder::class);
        self::assertInstanceOf(OperationRegistry::class, $existingRegistry);
        self::assertInstanceOf(AdminResponder::class, $responder);

        /** @var ArrayObject<int, array{input: array<string, mixed>, dry_run: bool}> $capturedInputs */
        $capturedInputs = new ArrayObject();
        $weightAwareApply = new class ($capturedInputs) implements OperationInterface {
            /**
             * @param ArrayObject<int, array{input: array<string, mixed>, dry_run: bool}> $captured
             */
            public function __construct(private readonly ArrayObject $captured) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'schema.apply',
                    description: 'Test weight-aware schema.apply',
                    inputSchema: [
                        'type' => 'object',
                        'properties' => [
                            'fields' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'entity_type' => ['type' => 'string'],
                                        'name' => ['type' => 'string'],
                                        'type' => ['type' => 'string'],
                                        'cardinality' => ['type' => 'integer'],
                                        'instances' => [
                                            'type' => 'array',
                                            'items' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'bundle' => ['type' => 'string'],
                                                    'label' => ['type' => 'string'],
                                                    'required' => ['type' => 'boolean'],
                                                    'api_visible' => ['type' => 'boolean'],
                                                    'weight' => ['type' => 'integer'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: ['schema.modify'],
                    mutatesState: true,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->captured->append(['input' => $input, 'dry_run' => $context->dryRun]);

                return new OperationResult(
                    data: [
                        'changed' => true,
                        'snapshot_id' => $context->dryRun ? null : 'snap_atomic_1',
                        'diff' => [
                            'added' => [],
                            'modified' => [
                                [
                                    'name' => 'field.instance.content.article.title',
                                    'before' => ['weight' => 0],
                                    'after' => ['weight' => 42],
                                ],
                            ],
                            'removed' => [],
                        ],
                    ],
                    dryRun: $context->dryRun,
                );
            }
        };

        $customRegistry = new OperationRegistry();
        foreach ($existingRegistry->all() as $op) {
            if ($op->metadata()->name !== 'schema.apply') {
                $customRegistry->register($op);
            }
        }
        $customRegistry->register($weightAwareApply);

        $customBus = new OperationBus(
            registry: $customRegistry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $controller = new SchemaAdminController(
            operationBus: $customBus,
            responder: $responder,
            operationRegistry: $customRegistry,
        );

        $adminActor = new AuthenticatedActor(id: 'user_admin', type: ActorType::Human, roleIds: ['role_admin']);

        $dryRunResp = $controller->reorderBundleFields(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/schema/field-order')
                ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $adminActor)
                ->withParsedBody([
                    'dry_run' => '1',
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'weights' => ['title' => '42'],
                ]),
        );
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunBody = (string) $dryRunResp->getBody();
        self::assertStringContainsString('Atomically updating 1 field weight(s) on content.article via schema.apply', $dryRunBody);
        self::assertStringContainsString('Updated: 1', $dryRunBody);
        self::assertStringContainsString('field.instance.content.article.title', $dryRunBody);
        self::assertStringNotContainsString('No configuration differences detected.', $dryRunBody);

        $liveResp = $controller->reorderBundleFields(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/schema/field-order')
                ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $adminActor)
                ->withParsedBody([
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'weights' => ['title' => '42'],
                ]),
        );
        self::assertSame(302, $liveResp->getStatusCode());
        self::assertSame('/admin/schema?status=field_order_saved', $liveResp->getHeaderLine('Location'));

        $recorded = $capturedInputs->getArrayCopy();
        self::assertCount(2, $recorded);
        self::assertTrue($recorded[0]['dry_run']);
        self::assertFalse($recorded[1]['dry_run']);
        $fields = $recorded[1]['input']['fields'] ?? null;
        self::assertIsArray($fields);
        $firstField = $fields[0] ?? null;
        self::assertIsArray($firstField);
        $instances = $firstField['instances'] ?? null;
        self::assertIsArray($instances);
        $firstInstance = $instances[0] ?? null;
        self::assertIsArray($firstInstance);
        self::assertSame(42, $firstInstance['weight'] ?? null);
    }

    public function testSchemaBuilderDetachAndDeleteWiringWithDryRunImpactPreviews(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        self::assertSame(302, $this->post('/admin/schema/entity-types', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
            'label' => 'Content',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
        ])->getStatusCode());
        self::assertSame(302, $this->post('/admin/schema/bundles/add-field', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'mode' => 'create',
            'name' => 'title',
            'type' => 'string',
            'label' => 'Title',
        ])->getStatusCode());

        // Upstream entity delete operations are registered by EntityModule
        $registry = $this->kernel->container()->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        self::assertTrue($registry->has('field_instance.detach'));
        self::assertTrue($registry->has('field_storage.delete'));
        self::assertTrue($registry->has('bundle.delete'));
        self::assertTrue($registry->has('entity_type.delete'));

        // Detach/Delete buttons render once operations are registered
        $htmlWithOps = (string) $this->get('/admin/schema', $cookie)->getBody();
        self::assertStringContainsString('/admin/schema/field-instances/detach', $htmlWithOps);
        self::assertStringContainsString('/admin/schema/field-storages/delete', $htmlWithOps);
        self::assertStringContainsString('/admin/schema/bundles/delete', $htmlWithOps);
        self::assertStringContainsString('/admin/schema/entity-types/delete', $htmlWithOps);

        // Deleting a field storage while still attached to a bundle returns 422 conflict
        $storageConflict = $this->post('/admin/schema/field-storages/delete', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'title',
        ]);
        self::assertSame(422, $storageConflict->getStatusCode());
        self::assertStringContainsString('still attached', (string) $storageConflict->getBody());

        // Dry-run impact previews + live executions
        $detachPreview = $this->post('/admin/schema/field-instances/detach', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
        ]);
        self::assertSame(200, $detachPreview->getStatusCode());
        self::assertStringContainsString('Impact check: 0 existing entities', (string) $detachPreview->getBody());
        self::assertStringContainsString('Detach Field Instance Live', (string) $detachPreview->getBody());

        $detachLive = $this->post('/admin/schema/field-instances/detach', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
        ]);
        self::assertSame(302, $detachLive->getStatusCode());
        self::assertSame('/admin/schema?status=field_instance_detached', $detachLive->getHeaderLine('Location'));

        $storagePreview = $this->post('/admin/schema/field-storages/delete', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'name' => 'title',
        ]);
        self::assertSame(200, $storagePreview->getStatusCode());
        self::assertStringContainsString('Impact check: 0 attached bundles remaining', (string) $storagePreview->getBody());

        $storageLive = $this->post('/admin/schema/field-storages/delete', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'name' => 'title',
        ]);
        self::assertSame(302, $storageLive->getStatusCode());
        self::assertSame('/admin/schema?status=field_storage_deleted', $storageLive->getHeaderLine('Location'));

        $bundlePreview = $this->post('/admin/schema/bundles/delete', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'entity_type' => 'content',
            'id' => 'article',
        ]);
        self::assertSame(200, $bundlePreview->getStatusCode());
        self::assertStringContainsString('Safe to delete bundle', (string) $bundlePreview->getBody());

        $bundleLive = $this->post('/admin/schema/bundles/delete', $cookie, [
            '_csrf' => $csrf,
            'entity_type' => 'content',
            'id' => 'article',
        ]);
        self::assertSame(302, $bundleLive->getStatusCode());
        self::assertSame('/admin/schema?status=bundle_deleted', $bundleLive->getHeaderLine('Location'));

        $etPreview = $this->post('/admin/schema/entity-types/delete', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'id' => 'content',
        ]);
        self::assertSame(200, $etPreview->getStatusCode());
        self::assertStringContainsString('Safe to delete entity type', (string) $etPreview->getBody());

        $etLive = $this->post('/admin/schema/entity-types/delete', $cookie, [
            '_csrf' => $csrf,
            'id' => 'content',
        ]);
        self::assertSame(302, $etLive->getStatusCode());
        self::assertSame('/admin/schema?status=entity_type_deleted', $etLive->getHeaderLine('Location'));

        // RBAC: schema_reader cannot detach or delete
        [$readerCookie, $readerCsrf] = $this->login('schema_reader', 'reader-password');
        self::assertSame(403, $this->post('/admin/schema/entity-types/delete', $readerCookie, [
            '_csrf' => $readerCsrf,
            'id' => 'content',
        ])->getStatusCode());
    }

    public function testConfigSyncSafeDefaultsPrefixFilterChipsAndSnapshotPagination(): void
    {
        $this->setConfig('entity.type.article', ['id' => 'article', 'label' => 'Article']);
        $this->setConfig('admin.settings', ['theme' => 'default', 'brand_name' => 'PhrameCMS']);
        $this->setConfig('site.active_only', ['keep' => true]);

        // Pre-populate sync storage with an extra file that must NOT be deleted when delete_extra is omitted/unchecked
        $this->syncStorage->write('site.sync_extra', ['preserve' => true]);
        $this->syncStorage->write('admin.settings', ['theme' => 'default', 'brand_name' => 'Synced Brand']);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET /admin/config renders delete_extra & delete_missing unchecked by default + quick prefix filter chips
        $indexResp = $this->get('/admin/config', $cookie);
        self::assertSame(200, $indexResp->getStatusCode());
        $indexHtml = (string) $indexResp->getBody();

        self::assertStringContainsString('<input type="checkbox" name="delete_extra" value="1">', $indexHtml);
        self::assertStringContainsString('<input type="checkbox" name="delete_missing" value="1">', $indexHtml);
        self::assertStringNotContainsString('name="delete_extra" value="1" checked', $indexHtml);
        self::assertStringNotContainsString('name="delete_missing" value="1" checked', $indexHtml);
        self::assertStringContainsString('href="/admin/config?prefix=entity."', $indexHtml);
        self::assertStringContainsString('href="/admin/config?prefix=admin."', $indexHtml);
        self::assertStringContainsString('Showing latest ', $indexHtml);

        // 2. Quick prefix chip filtering works for entity.* and admin.*
        $entityChipResp = $this->get('/admin/config?prefix=entity.', $cookie);
        self::assertSame(200, $entityChipResp->getStatusCode());
        $entityChipHtml = (string) $entityChipResp->getBody();
        self::assertStringContainsString('entity.type.article', $entityChipHtml);
        self::assertStringContainsString('class="filter-chip is-active"', $entityChipHtml);

        $adminChipResp = $this->get('/admin/config?prefix=admin.', $cookie);
        self::assertSame(200, $adminChipResp->getStatusCode());
        self::assertStringContainsString('admin.settings', (string) $adminChipResp->getBody());

        // 3. Export without delete_extra does NOT delete extra files in sync storage
        $safeExport = $this->post('/admin/config/export', $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(302, $safeExport->getStatusCode());
        self::assertSame('/admin/config?status=exported', $safeExport->getHeaderLine('Location'));
        self::assertNotNull($this->syncStorage->read('site.sync_extra'), 'Export must not delete extra sync files unless delete_extra=1 is checked.');

        // 4. Import without delete_missing does NOT delete active configs missing from sync storage
        $this->syncStorage->delete('site.active_only');
        $safeImport = $this->post('/admin/config/import', $cookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(302, $safeImport->getStatusCode());
        self::assertSame('/admin/config?status=imported', $safeImport->getHeaderLine('Location'));
        self::assertSame(['keep' => true], $this->getConfig('site.active_only'), 'Import must not delete missing active configs unless delete_missing=1 is checked.');

        // 5. Snapshot windowing & pagination (>20 snapshots)
        for ($i = 1; $i <= 23; ++$i) {
            $this->setConfig('site.counter', ['n' => $i], 'Bump #' . $i);
        }

        $totalSnapshots = count($this->listSnapshots());
        self::assertGreaterThan(20, $totalSnapshots);

        $page1Resp = $this->get('/admin/config', $cookie);
        self::assertSame(200, $page1Resp->getStatusCode());
        $page1Html = (string) $page1Resp->getBody();
        self::assertStringContainsString(sprintf('Showing latest 20 of %d snapshots', $totalSnapshots), $page1Html);
        self::assertStringContainsString('Page 1 of 2', $page1Html);
        self::assertStringContainsString('snapshot_page=2', $page1Html);

        $page2Resp = $this->get('/admin/config?snapshot_page=2', $cookie);
        self::assertSame(200, $page2Resp->getStatusCode());
        $page2Html = (string) $page2Resp->getBody();
        self::assertStringContainsString(sprintf('Showing 21–%d of %d snapshots', $totalSnapshots, $totalSnapshots), $page2Html);
        self::assertStringContainsString('Page 2 of 2', $page2Html);
    }

    private function systemContext(): ExecutionContext
    {
        return new ExecutionContext(
            actor: new AuthenticatedActor(
                id: 'user_admin',
                type: ActorType::Human,
                roleIds: ['role_admin'],
            ),
            correlationId: 'test-setup',
        );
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
