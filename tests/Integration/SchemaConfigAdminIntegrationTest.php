<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\ConfigAdminController;
use PhrameCms\Admin\Http\SchemaAdminController;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\AbstractFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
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
        $this->setConfig('site.settings', [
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

        self::assertStringContainsString('site.settings', $indexHtml);
        self::assertStringContainsString('Active Storage vs. Sync Directory Diff', $indexHtml);
        self::assertStringContainsString('1 pending change(s)', $indexHtml);
        self::assertStringContainsString('/admin/config/view/site.settings', $indexHtml);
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
        $viewResp = $this->get('/admin/config/view/site.settings', $cookie);
        self::assertSame(200, $viewResp->getStatusCode());
        self::assertSecurityHeadersPresent($viewResp);
        $viewHtml = (string) $viewResp->getBody();
        self::assertStringContainsString('site.settings', $viewHtml);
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
        self::assertSame(['site.settings'], $this->syncStorage->listAll());

        $inSyncResp = $this->get('/admin/config?status=exported', $cookie);
        self::assertSame(200, $inSyncResp->getStatusCode());
        $inSyncHtml = (string) $inSyncResp->getBody();
        self::assertStringContainsString('Active configuration exported to sync storage successfully.', $inSyncHtml);
        self::assertStringContainsString('In Sync', $inSyncHtml);

        // 5. Mutate site.settings (creates a pre-mutation snapshot capturing "Original Tagline")
        $this->setConfig('site.settings', [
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
        $stillMutated = $this->getConfig('site.settings');
        self::assertSame('Mutated Tagline', $stillMutated['tagline'] ?? null);

        // 7. Apply live config.rollback -> 302 and exact prior state restored
        $liveRollback = $this->post('/admin/config/rollback', $cookie, [
            '_csrf' => $csrf,
            'snapshot_id' => $preMutationSnapshotId,
            'reason' => 'Restore original tagline',
        ]);
        self::assertSame(302, $liveRollback->getStatusCode());
        self::assertSame('/admin/config?status=rolled_back', $liveRollback->getHeaderLine('Location'));

        $restored = $this->getConfig('site.settings');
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
        $this->setConfig('site.settings', ['name' => 'Old Site']);
        $this->setConfig('site.obsolete', ['flag' => true]);

        // Populate sync storage with created, updated, and deleted differences
        $this->syncStorage->write('site.settings', ['name' => 'Imported Site']);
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
        self::assertStringContainsString('site.settings', $dryRunHtml);
        self::assertStringContainsString('site.obsolete', $dryRunHtml);
        self::assertStringContainsString('Apply Import Live', $dryRunHtml);

        // Active storage remains untouched after dry-run
        self::assertSame('Old Site', $this->getConfig('site.settings')['name'] ?? null);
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

        self::assertSame('Imported Site', $this->getConfig('site.settings')['name'] ?? null);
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
        $this->setConfig('site.settings', ['name' => 'No Sync Site']);
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        $indexResp = $this->get('/admin/config', $cookie);
        self::assertSame(200, $indexResp->getStatusCode());
        $html = (string) $indexResp->getBody();
        self::assertStringContainsString('Not configured', $html);
        self::assertStringContainsString('No sync storage configured', $html);
        self::assertStringContainsString('site.settings', $html);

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
        $this->setConfig('site.settings', ['name' => 'Protected']);
        $this->setConfig('site.settings', ['name' => 'Protected v2']);
        $snapshotId = $this->listSnapshots()[0]['id'];

        // 1. User with schema.read + config.read ONLY (lacking schema.modify, config.export, config.import)
        [$readOnlyCookie, $readOnlyCsrf] = $this->login('readonly_user', 'readonly-password');

        self::assertSame(200, $this->get('/admin/schema', $readOnlyCookie)->getStatusCode());
        self::assertSame(200, $this->get('/admin/config', $readOnlyCookie)->getStatusCode());
        self::assertSame(200, $this->get('/admin/config/view/site.settings', $readOnlyCookie)->getStatusCode());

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
        self::assertSame(403, $this->get('/admin/config/view/site.settings', $noPermCookie)->getStatusCode());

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
            self::fail('Expected AdminException for SchemaAdminController without actor.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }

        $configController = $this->kernel->container()->get(ConfigAdminController::class);
        self::assertInstanceOf(ConfigAdminController::class, $configController);

        try {
            $configController->index($this->psr17->createServerRequest('GET', 'http://localhost/admin/config'));
            self::fail('Expected AdminException for ConfigAdminController without actor.');
        } catch (AdminException $exception) {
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
        $this->setConfig('site.settings', ['name' => 'Initial Site'], 'Initial setup');
        $this->setConfig('site.settings', ['name' => 'Human Updated Site'], 'Human snapshot');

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
                'name' => 'site.settings',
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
            '/<td><code>title<\/code><\/td>\s*<td>Headline<\/td>\s*<td><code>string<\/code><\/td>\s*<td><code>-10<\/code><\/td>.*?'
            . '<td><code>summary<\/code><\/td>\s*<td>Summary<\/td>\s*<td><code>string<\/code><\/td>\s*<td><code>0<\/code><\/td>.*?'
            . '<td><code>tags<\/code><\/td>\s*<td>Tags<\/td>\s*<td><code>string<\/code><\/td>\s*<td><code>0<\/code><\/td>.*?'
            . '<td><code>body<\/code><\/td>\s*<td>Body<\/td>\s*<td><code>text<\/code><\/td>\s*<td><code>10<\/code><\/td>/s',
            $schemaHtml,
        );

        // 7. Schema reader (schema.read only, without config.read) also renders weights and exact order from x-phrame-weight
        [$schemaReaderCookie] = $this->login('schema_reader', 'reader-password');
        $readerResp = $this->get('/admin/schema', $schemaReaderCookie);
        self::assertSame(200, $readerResp->getStatusCode());
        $readerHtml = (string) $readerResp->getBody();
        self::assertStringContainsString('<th>Weight</th>', $readerHtml);
        self::assertMatchesRegularExpression(
            '/<td><code>title<\/code><\/td>.*?<td><code>-10<\/code><\/td>.*?'
            . '<td><code>summary<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>tags<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>body<\/code><\/td>.*?<td><code>10<\/code><\/td>/s',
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
            '/<td><code>title<\/code><\/td>.*?<td><code>-10<\/code><\/td>.*?'
            . '<td><code>summary<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>tags<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>body<\/code><\/td>.*?<td><code>10<\/code><\/td>/s',
            (string) $alteredAdminResp->getBody(),
        );

        // Schema reader (no config.read) falls back to 0 for title -> alphabetical among 0-weight fields (summary, tags, title) then body (10)
        $alteredReaderResp = $this->get('/admin/schema', $schemaReaderCookie);
        self::assertSame(200, $alteredReaderResp->getStatusCode());
        self::assertMatchesRegularExpression(
            '/<td><code>summary<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>tags<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>title<\/code><\/td>.*?<td><code>0<\/code><\/td>.*?'
            . '<td><code>body<\/code><\/td>.*?<td><code>10<\/code><\/td>/s',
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
            passwordHash: password_hash('admin-password', PASSWORD_ARGON2ID),
        ));

        $users->save(new User(
            id: 'user_readonly',
            username: 'readonly_user',
            email: 'readonly@example.test',
            active: true,
            roleIds: ['role_readonly'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: password_hash('readonly-password', PASSWORD_ARGON2ID),
        ));

        $users->save(new User(
            id: 'user_schema_reader',
            username: 'schema_reader',
            email: 'schema@example.test',
            active: true,
            roleIds: ['role_schema_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: password_hash('reader-password', PASSWORD_ARGON2ID),
        ));

        $users->save(new User(
            id: 'user_noperm',
            username: 'noperm_user',
            email: 'noperm@example.test',
            active: true,
            roleIds: ['role_noperm'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: password_hash('noperm-password', PASSWORD_ARGON2ID),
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
