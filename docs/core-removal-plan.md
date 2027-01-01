# H-Dashboard Core — removal plan inventory

Source: asgarimehdi/h-dashboard beta `065f2711`; branch base `94dfec67` (core main `d268b479` + beta). Generated from the actual tree.

## Preserve
- GIS infrastructure: province/county data, organizational units + geographic relationships, boundaries/polygons, coordinates/PostGIS, reusable map components/services/offline assets.
- Auth, organizational hierarchy/units, HR/kargozini personnel, theme, shared UI/layout, users/roles/permissions, activity log, backup, settings/profile/search (repaired). (Todo/calendar was preserved through stage 5 and removed in stage 6, periodic maintenance in stage 7, and generic notifications in stage 8 — see the stage notes at the end.)

## Remove
Ticketing, diseases/disease management, existing GIS dashboard (disease map/heatmap + GIS dashboard pages/widgets), Zabbix integration/monitoring, hardware management, todo/calendar (+ daily-reports chain, stage 6), periodic maintenance (stage 7), and generic notifications (stage 8) — with all exclusive dependencies.

## Removal order
1. Zabbix (most self-contained)
2. Hardware (+ maintenance if hardware-only)
3. Diseases + GIS dashboard (preserve GIS infra)
4. Ticketing (most coupled: notifications/search/reports/dashboard)
5. Shared-reference repair: routes/api, navigation, dashboard, search, reports, seeders/permissions, backup/activity, config/env, docs
6. Tests/CI/docs, fresh migrate+seed validation, PR to h-dashboard-core:main (no merge without owner review)


## Ticketing — 92 paths matching keywords

- `app/Http/Controllers/Api/TicketCommentController.php`
- `app/Http/Controllers/Api/TicketController.php`
- `app/Http/Controllers/TicketAttachmentController.php`
- `app/Http/Resources/TicketActorResource.php`
- `app/Http/Resources/TicketCommentResource.php`
- `app/Http/Resources/TicketDetailResource.php`
- `app/Http/Resources/TicketResource.php`
- `app/Models/Ticket.php`
- `app/Models/TicketComment.php`
- `app/Models/TicketCommentReaction.php`
- `app/Policies/TicketCommentPolicy.php`
- `app/Rules/TicketTargetUnit.php`
- `app/Services/TicketTransitionFailure.php`
- `app/Services/TicketTransitionResult.php`
- `app/Services/TicketTransitionService.php`
- `app/Traits/TicketsInboxFlow.php`
- `app/Traits/TicketsQueryScopes.php`
- `database/factories/TicketFactory.php`
- `database/migrations/2025_12_26_000001_create_tickets_table.php`
- `database/migrations/2025_12_26_000002_add_task_id_and_deadline_to_tickets_table.php`
- `database/migrations/2026_07_28_000001_add_medium_priority_to_tickets_table.php`
- `database/migrations/2026_07_29_235959_add_composite_indexes_to_tickets_table.php`
- `database/migrations/2026_07_31_215205_add_task_id_status_composite_index_to_tickets_table.php`
- `database/migrations/2026_08_03_002725_create_ticket_comments_table.php`
- `database/migrations/2026_08_03_002729_create_ticket_comment_reactions_table.php`
- `database/migrations/2026_08_29_000005_make_tickets_user_id_nullable.php`
- `database/migrations/2026_09_29_000001_add_completed_at_index_to_tickets_table.php`
- `database/migrations/2026_10_08_000001_add_trgm_indexes_to_tickets_and_todos_search.php`
- `database/migrations/2026_10_10_000001_add_archived_at_to_tickets_table.php`
- `database/migrations/2026_10_20_000002_add_folded_trgm_indexes_to_tickets_search.php`
- `database/migrations/2026_11_22_000001_add_generation_identity_to_todos_and_tickets.php`
- `database/seeders/TicketSeeder.php`
- `docs/contracts/analysis/current-api-ticket-task-implementation-audit-v4.0.md`
- `docs/contracts/modules/ticket-query-comments-and-activities-v2.1.md`
- `docs/contracts/modules/ticket-types-dynamic-fields-priority-deadlines-v2.2.md`
- `docs/contracts/modules/ticket-workflow-operations-v2.0.md`
- `docs/contracts/modules/tickets-and-organizational-requests-v1.9.md`
- `public/vendor/blade-heroicons/c-ticket.svg`
- `public/vendor/blade-heroicons/m-ticket.svg`
- `public/vendor/blade-heroicons/o-ticket.svg`
- `public/vendor/blade-heroicons/s-ticket.svg`
- `resources/views/components/help/content/tickets.blade.php`
- `resources/views/livewire/tickets/_comment-node.blade.php`
- `resources/views/livewire/tickets/ticket-comments.blade.php`
- `"resources/views/livewire/tickets/\342\232\241create.blade.php"`
- `"resources/views/livewire/tickets/\342\232\241inbox.blade.php"`
- `"resources/views/livewire/tickets/\342\232\241monitoring.blade.php"`
- `tests/Feature/DashboardOpenTicketDefinitionTest.php`
- `tests/Feature/DashboardTicketChartTest.php`
- `tests/Feature/TicketApiMetaTargetsTest.php`
- `tests/Feature/TicketApiTest.php`
- `tests/Feature/TicketAttachmentCleanupTest.php`
- `tests/Feature/TicketAttachmentDownloadTest.php`
- `tests/Feature/TicketAttachmentUploadTest.php`
- `tests/Feature/TicketCommentApiComprehensiveTest.php`
- `tests/Feature/TicketCommentAtomicityTest.php`
- `tests/Feature/TicketCommentConcurrencyTest.php`
- `tests/Feature/TicketCommentModelTest.php`
- `tests/Feature/TicketCommentPolicyTest.php`
- `tests/Feature/TicketCommentTest.php`
- `tests/Feature/TicketCommentsEdgeCasesTest.php`
- `tests/Feature/TicketCommentsLivewireTest.php`
- `tests/Feature/TicketCommentsRefreshTest.php`
- `tests/Feature/TicketControllerEdgeCasesTest.php`
- `tests/Feature/TicketCreateTargetLockTest.php`
- `tests/Feature/TicketForwardTargetLockTest.php`
- `tests/Feature/TicketLockScopeRaceTest.php`
- `tests/Feature/TicketModelTest.php`
- `tests/Feature/TicketPriorityVocabularyTest.php`
- `tests/Feature/TicketStatusTransitionTest.php`
- `tests/Feature/TicketTaskCompletionConcurrencyTest.php`
- `tests/Feature/TicketTransitionNotificationTest.php`
- `tests/Feature/TicketTransitionParityTest.php`
- `tests/Feature/TicketWorkflowTest.php`
- `tests/Feature/TicketsCreateAtomicityTest.php`
- `tests/Feature/TicketsCreateAttachmentValidationTest.php`
- `tests/Feature/TicketsCreateLivewireTest.php`
- `tests/Feature/TicketsFilterParityTest.php`
- `tests/Feature/TicketsInboxAttachmentAtomicityTest.php`
- `tests/Feature/TicketsInboxLivewireTest.php`
- `tests/Feature/TicketsMonitoringLivewireTest.php`
- `tests/Feature/TicketsMonitoringUnitScopeTest.php`
- `tests/Feature/TicketsPagesTest.php`
- `tests/Feature/TicketsTodosTrgmIndexTest.php`
- `tests/Feature/UnitTicketCapabilityTest.php`
- `tests/e2e/create-ticket-transition-fixture.php`
- `tests/e2e/dashboard/ticket-trend-window.spec.ts`
- `tests/e2e/reports/tickets-todos.spec.ts`
- `tests/e2e/tickets/inbox.spec.ts`
- `tests/e2e/tickets/monitoring.spec.ts`
- `tests/e2e/tickets/new.spec.ts`
- `tests/e2e/tickets/transitions.spec.ts`

## Diseases — 55 paths matching keywords

- `app/Http/Controllers/Api/DiseaseMapController.php`
- `app/Http/Requests/DiseaseMapRequest.php`
- `app/Http/Requests/DiseasePeriodRequest.php`
- `app/Models/Disease.php`
- `app/Models/DiseaseCase.php`
- `app/Models/DiseaseFieldDef.php`
- `app/Models/Patient.php`
- `app/Services/Disease/DiseaseAggregationService.php`
- `app/Services/Disease/DiseaseCaseService.php`
- `app/Services/Disease/DiseaseFieldValidator.php`
- `app/Services/Disease/DiseaseMapService.php`
- `app/Services/Disease/DiseaseScope.php`
- `app/Services/PatientService.php`
- `app/Traits/BuildsDiseaseCaseForm.php`
- `database/factories/DiseaseCaseFactory.php`
- `database/factories/DiseaseFactory.php`
- `database/factories/PatientFactory.php`
- `database/migrations/2026_10_25_000001_create_patients_table.php`
- `database/migrations/2026_10_25_000002_create_diseases_table.php`
- `database/migrations/2026_10_25_000003_create_disease_field_defs_table.php`
- `database/migrations/2026_10_25_000004_create_disease_cases_table.php`
- `database/migrations/2026_10_26_000001_drop_city_from_patients_table.php`
- `database/migrations/2026_11_28_000001_add_folded_columns_to_patients.php`
- `database/migrations/2026_12_24_000001_add_recorded_by_user_to_disease_cases.php`
- `database/seeders/DemoDiseaseDataSeeder.php`
- `database/seeders/DiseaseSeeder.php`
- `docs/adr/0002-mobile-disease-write-rejected.md`
- `docs/adr/0003-patient-registry-visibility.md`
- `docs/contracts/modules/health-cases-and-diseases-module-v2.6.md`
- `resources/js/disease-heat.js`
- `resources/views/components/help/content/disease.blade.php`
- `resources/views/livewire/disease/_case-fields.blade.php`
- `resources/views/livewire/disease/create.blade.php`
- `resources/views/livewire/disease/index.blade.php`
- `resources/views/livewire/disease/manage.blade.php`
- `resources/views/livewire/disease/partials/patient-form.blade.php`
- `resources/views/livewire/disease/patients.blade.php`
- `tests/Feature/DemoDiseaseDataSeederTest.php`
- `tests/Feature/DiseaseAccessTest.php`
- `tests/Feature/DiseaseAggregationTest.php`
- `tests/Feature/DiseaseApiTest.php`
- `tests/Feature/DiseaseCaseCrudTest.php`
- `tests/Feature/DiseaseCaseLockingConcurrencyTest.php`
- `tests/Feature/DiseaseCaseServiceTest.php`
- `tests/Feature/DiseaseFieldValidationTest.php`
- `tests/Feature/DiseaseManageGuardTest.php`
- `tests/Feature/DiseaseManageTest.php`
- `tests/Feature/DiseaseRoutesTest.php`
- `tests/Feature/DiseaseSchemaTest.php`
- `tests/Feature/DiseaseVisibilityScopeTest.php`
- `tests/Feature/PatientRegistryServiceTest.php`
- `tests/Feature/PatientSearchTest.php`
- `tests/e2e/maps/disease-layer.spec.ts`
- `tests/e2e/security/disease-gis-scope.spec.ts`
- `tests/js/disease-heat.test.js`

## GIS dashboard / map — 99 paths matching keywords

- `app/Http/Controllers/Api/DiseaseMapController.php`
- `app/Http/Controllers/Api/GisController.php`
- `app/Http/Requests/DiseaseMapRequest.php`
- `app/Http/Requests/GisRequest.php`
- `app/Services/Disease/DiseaseMapService.php`
- `app/Services/MapBoundaryService.php`
- `app/Support/Backup/TableRegistry.php`
- `app/Support/ContractFixtures/AliasRegistry.php`
- `app/Support/ContractFixtures/RunRegistry.php`
- `app/Support/MapGateway.php`
- `config/map.php`
- `docs/adr/0003-patient-registry-visibility.md`
- `docs/agents/maps.md`
- `docs/contracts/analysis/api-endpoint-inventory-and-core-mapping-v3.6.md`
- `docs/contracts/analysis/api-module-coverage-and-completion-roadmap-v2.9.md`
- `docs/contracts/api/api-resource-and-operation-map-v0.7.md`
- `docs/contracts/roadmap/final-api-audit-decision-matrix-and-backend-execution-v4.2.md`
- `docs/contracts/roadmap/final-contract-coverage-and-php-rust-implementation-roadmap-v3.4.md`
- `docs/contracts/tests/fixture-validation-and-laravel-mapping-v1.md`
- `docs/map-2446-screenshots/after-dark-close.png`
- `docs/map-2446-screenshots/after-dark-province.png`
- `docs/map-2446-screenshots/after-light-close.png`
- `docs/map-2446-screenshots/after-light-province.png`
- `docs/map-2446-screenshots/before-dark-close.png`
- `docs/map-2446-screenshots/before-dark-province.png`
- `docs/map-2446-screenshots/before-light-close.png`
- `docs/map-2446-screenshots/before-light-province.png`
- `docs/map-2452-screenshots/after-dark-desktop.png`
- `docs/map-2452-screenshots/after-dark-mobile.png`
- `docs/map-2452-screenshots/after-light-desktop.png`
- `docs/map-2452-screenshots/after-light-mobile.png`
- `docs/map-2452-screenshots/before-dark-desktop.png`
- `docs/map-2452-screenshots/before-dark-mobile.png`
- `docs/map-2452-screenshots/before-light-desktop.png`
- `docs/map-2452-screenshots/before-light-mobile.png`
- `public/vendor/blade-heroicons/c-map-pin.svg`
- `public/vendor/blade-heroicons/c-map.svg`
- `public/vendor/blade-heroicons/m-map-pin.svg`
- `public/vendor/blade-heroicons/m-map.svg`
- `public/vendor/blade-heroicons/o-map-pin.svg`
- `public/vendor/blade-heroicons/o-map.svg`
- `public/vendor/blade-heroicons/s-map-pin.svg`
- `public/vendor/blade-heroicons/s-map.svg`
- `resources/js/map-dashboard.js`
- `resources/js/map-host.js`
- `resources/js/map-layers.js`
- `resources/js/map-pages.js`
- `resources/js/map-store.js`
- `resources/views/components/help/content/maps.blade.php`
- `resources/views/livewire/map/map-dashboard.blade.php`
- `resources/views/livewire/maps/county.blade.php`
- `resources/views/livewire/maps/map.blade.php`
- `resources/views/livewire/maps/point.blade.php`
- `resources/views/livewire/maps/route.blade.php`
- `resources/views/livewire/maps/route2.blade.php`
- `resources/views/livewire/maps/unit.blade.php`
- `resources/views/livewire/reports/map-no-boundary.blade.php`
- `resources/views/livewire/units/map.blade.php`
- `tests/Feature/ApiQueryExceptionMappingTest.php`
- `tests/Feature/BackupRegistryTest.php`
- `tests/Feature/GisApiTest.php`
- `tests/Feature/HardwareGisCacheTest.php`
- `tests/Feature/MapDashboardLivewireTest.php`
- `tests/Feature/MapDashboardTest.php`
- `tests/Feature/MapGatewayTest.php`
- `tests/Feature/MapHostWireKeyTest.php`
- `tests/Feature/MapPopupEscapingTest.php`
- `tests/Feature/MapsCountyLivewireTest.php`
- `tests/Feature/MapsMapLivewireTest.php`
- `tests/Feature/MapsPagesTest.php`
- `tests/Feature/MapsPointLivewireTest.php`
- `tests/Feature/MapsRoute2LivewireTest.php`
- `tests/Feature/MapsRouteLivewireTest.php`
- `tests/Feature/MapsUnitLivewireTest.php`
- `tests/Feature/MapsVoltTest.php`
- `tests/Feature/PatientRegistryServiceTest.php`
- `tests/Feature/ReportsMapNoBoundaryLivewireTest.php`
- `tests/Feature/UnitsMapBoundaryConcurrencyTest.php`
- `tests/Feature/UnitsMapLivewireTest.php`
- `tests/Unit/ContractFixtureRunRegistryTest.php`
- `tests/e2e/maps/auth-failure.spec.ts`
- `tests/e2e/maps/county-route.spec.ts`
- `tests/e2e/maps/disease-layer.spec.ts`
- `tests/e2e/maps/layers.spec.ts`
- `tests/e2e/maps/malformed-feature.spec.ts`
- `tests/e2e/maps/map-header-parity.spec.ts`
- `tests/e2e/maps/no-api-token.spec.ts`
- `tests/e2e/maps/popup-xss.spec.ts`
- `tests/e2e/maps/route2-geocoding.spec.ts`
- `tests/e2e/maps/routing-url.spec.ts`
- `tests/e2e/maps/spa-navigation.spec.ts`
- `tests/e2e/maps/unit-details-modal.spec.ts`
- `tests/e2e/maps/unit-filters.spec.ts`
- `tests/e2e/organization/unit-map-boundary.spec.ts`
- `tests/e2e/organization/units-map-icon.spec.ts`
- `tests/e2e/reports/map-no-boundary.spec.ts`
- `tests/e2e/security/disease-gis-scope.spec.ts`
- `tests/e2e/theme/dark-calendars-maps.spec.ts`
- `tests/js/map-store.test.js`

## Zabbix — 26 paths matching keywords

- `app/Console/Commands/SyncZabbix.php`
- `app/Jobs/SyncZabbixJob.php`
- `app/Models/ZabbixDevice.php`
- `app/Models/ZabbixSyncLog.php`
- `app/Services/Zabbix/ServiceZabbixClient.php`
- `app/Services/Zabbix/ZabbixClient.php`
- `app/Services/Zabbix/ZabbixResult.php`
- `app/Services/ZabbixService.php`
- `database/factories/ZabbixDeviceFactory.php`
- `database/migrations/2026_09_25_000001_create_zabbix_devices_table.php`
- `database/migrations/2026_09_30_000002_create_zabbix_sync_logs_table.php`
- `database/migrations/2026_11_11_000001_drop_consecutive_failures_from_zabbix_sync_logs_table.php`
- `database/seeders/ZabbixDeviceSeeder.php`
- `docs/agents/zabbix.md`
- `docs/contracts/analysis/current-api-files-notifications-reporting-audit-zabbix-audit-v4.1.md`
- `docs/contracts/integrations/zabbix-monitoring-integration-v3.3.md`
- `resources/js/zabbix-gauges.js`
- `resources/views/components/help/content/zabbix-devices.blade.php`
- `resources/views/livewire/it/zabbix-devices.blade.php`
- `tests/Feature/SyncZabbixCommandTest.php`
- `tests/Feature/SyncZabbixObservabilityTest.php`
- `tests/Feature/ZabbixDeviceTest.php`
- `tests/Unit/ZabbixAdapterTest.php`
- `tests/Unit/ZabbixServiceTest.php`
- `tests/e2e/it/zabbix-unavailable.spec.ts`
- `tests/js/zabbix-gauges.test.js`

## Hardware — 117 paths matching keywords

- `app/Console/Commands/GenerateDueMaintenance.php`
- `app/Exceptions/HardwareWriteException.php`
- `app/Exports/HardwareAuditsExport.php`
- `app/Exports/HardwareExport.php`
- `app/Http/Controllers/Api/HardwareAuditController.php`
- `app/Http/Controllers/Api/HardwareController.php`
- `app/Http/Controllers/Api/HardwareExportController.php`
- `app/Imports/HardwareImport.php`
- `app/Jobs/ImportHardwareJob.php`
- `app/Models/Hardware.php`
- `app/Models/HardwareAudit.php`
- `app/Models/MaintenanceSchedule.php`
- `app/Observers/HardwareAuditObserver.php`
- `app/Services/HardwareAuditScope.php`
- `app/Services/HardwareBulkAuditWriter.php`
- `app/Services/HardwareRestoreResolver.php`
- `app/Services/HardwareWriteService.php`
- `app/Support/HardwareAuditChange.php`
- `app/Support/HardwareFilters.php`
- `app/Support/HardwareRules.php`
- `app/Traits/HardwareIndexHelpers.php`
- `database/factories/HardwareFactory.php`
- `database/migrations/2026_07_24_194955_create_hardwares_table.php`
- `database/migrations/2026_07_29_041643_add_indexes_to_hardwares_table.php`
- `database/migrations/2026_08_03_003100_create_hardware_audits_table.php`
- `database/migrations/2026_08_03_133916_migrate_hardware_histories_to_audits.php`
- `database/migrations/2026_08_11_000001_add_gin_index_to_hardware_audits_changes.php`
- `database/migrations/2026_08_26_000001_add_trgm_indexes_to_hardware_and_units_search.php`
- `database/migrations/2026_08_29_000003_create_maintenance_schedules_table.php`
- `database/migrations/2026_09_06_000003_add_trigram_indexes_to_hardware_and_persons.php`
- `database/migrations/2026_10_06_000001_add_unit_id_index_to_maintenance_schedules_table.php`
- `database/migrations/2026_10_09_000001_normalize_bulk_delete_hardware_audit_changes.php`
- `database/migrations/2026_11_16_000001_drop_duplicate_hardware_trgm_indexes.php`
- `database/seeders/HardwareHistorySeeder.php`
- `database/seeders/HardwareSeeder.php`
- `database/seeders/data/hardware_histories_data.php`
- `database/seeders/data/hardwares_data.php`
- `docs/contracts/modules/periodic-equipment-maintenance-module-v3.1.md`
- `resources/views/components/help/content/hardware-import.blade.php`
- `resources/views/components/help/content/hardware.blade.php`
- `resources/views/components/help/content/maintenance.blade.php`
- `resources/views/livewire/hardware/_form-create.blade.php`
- `resources/views/livewire/hardware/_form-edit.blade.php`
- `resources/views/livewire/hardware/_toolbar.blade.php`
- `resources/views/livewire/hardware/audit-modal.blade.php`
- `resources/views/livewire/hardware/filters.blade.php`
- `resources/views/livewire/hardware/import-hardware/import-hardware.blade.php`
- `resources/views/livewire/hardware/index.blade.php`
- `resources/views/livewire/hardware/table.blade.php`
- `resources/views/livewire/hardware/trash-modal.blade.php`
- `resources/views/livewire/maintenance/index.blade.php`
- `resources/views/livewire/partials/import-wizard-cells-hardware.blade.php`
- `resources/views/livewire/partials/import-wizard-hint-hardware.blade.php`
- `tests/Feature/GenerateDueMaintenanceCommandTest.php`
- `tests/Feature/HardwareApiTest.php`
- `tests/Feature/HardwareAuditChangesNormalizationMigrationTest.php`
- `tests/Feature/HardwareAuditControllerTest.php`
- `tests/Feature/HardwareAuditDetailTest.php`
- `tests/Feature/HardwareAuditLivewireTest.php`
- `tests/Feature/HardwareAuditMigrationTest.php`
- `tests/Feature/HardwareAuditModalLivewireTest.php`
- `tests/Feature/HardwareAuditModelTest.php`
- `tests/Feature/HardwareAuditObserverRequestTest.php`
- `tests/Feature/HardwareAuditObserverTest.php`
- `tests/Feature/HardwareAuditRestoreFieldAwareTest.php`
- `tests/Feature/HardwareAuditRollbackAllowlistTest.php`
- `tests/Feature/HardwareAuditRollbackBooleanTest.php`
- `tests/Feature/HardwareAuditScopeTest.php`
- `tests/Feature/HardwareAuditTest.php`
- `tests/Feature/HardwareAuditsExportTest.php`
- `tests/Feature/HardwareBulkAuditAtomicityTest.php`
- `tests/Feature/HardwareBulkAuditSuppressionTest.php`
- `tests/Feature/HardwareBulkDeleteAuditTest.php`
- `tests/Feature/HardwareBulkDeleteFailureTest.php`
- `tests/Feature/HardwareBulkLockTest.php`
- `tests/Feature/HardwareBulkMarkAuditTest.php`
- `tests/Feature/HardwareBulkMarkConcurrencyTest.php`
- `tests/Feature/HardwareBulkOperationsTest.php`
- `tests/Feature/HardwareColumnVisibilityTest.php`
- `tests/Feature/HardwareDeletedRestoreTest.php`
- `tests/Feature/HardwareExportBadRowTest.php`
- `tests/Feature/HardwareExportImportRoundTripTest.php`
- `tests/Feature/HardwareExportNormalizationTest.php`
- `tests/Feature/HardwareExportTest.php`
- `tests/Feature/HardwareFilterParityTest.php`
- `tests/Feature/HardwareFiltersLivewireTest.php`
- `tests/Feature/HardwareFoldingScopeTest.php`
- `tests/Feature/HardwareGisCacheTest.php`
- `tests/Feature/HardwareImport/HardwareImportCharacterizationTest.php`
- `tests/Feature/HardwareImport/HardwareImportEdgeCasesTest.php`
- `tests/Feature/HardwareImport/HardwareImportTest.php`
- `tests/Feature/HardwareImportLivewireTest.php`
- `tests/Feature/HardwareIndexLivewireTest.php`
- `tests/Feature/HardwareModelTest.php`
- `tests/Feature/HardwareRestoreConcurrencyTest.php`
- `tests/Feature/HardwareRestoreRaceTest.php`
- `tests/Feature/HardwareRestoreScopeTest.php`
- `tests/Feature/HardwareRestoreSequenceTest.php`
- `tests/Feature/HardwareScopeTest.php`
- `tests/Feature/HardwareTableLivewireTest.php`
- `tests/Feature/HardwareTrashModalLivewireTest.php`
- `tests/Feature/HardwareTrgmIndexTest.php`
- `tests/Feature/HardwareUnitFilterTest.php`
- `tests/Feature/HardwareWriteServiceTest.php`
- `tests/Feature/Jobs/ImportHardwareJobTest.php`
- `tests/Feature/MaintenanceLivewireTest.php`
- `tests/Feature/PersonHardwareConcurrencyTest.php`
- `tests/Unit/HardwareAuditChangeTest.php`
- `tests/Unit/HardwareImportNormalizationTest.php`
- `tests/Unit/HardwareRulesTest.php`
- `tests/e2e/hardware-audit-fixture.php`
- `tests/e2e/hardware/audit-rollback-restore.spec.ts`
- `tests/e2e/hardware/audit-trail.spec.ts`
- `tests/e2e/hardware/bulk.spec.ts`
- `tests/e2e/hardware/edit-inline.spec.ts`
- `tests/e2e/hardware/import-export.spec.ts`
- `tests/e2e/hardware/list-filters.spec.ts`

## Tree shape


### app/ (258)

- `app/Support`: 60
- `app/Http`: 44
- `app/Services`: 42
- `app/Models`: 35
- `app/Console`: 16
- `app/Jobs`: 10
- `app/Traits`: 9
- `app/View`: 9
- `app/Rules`: 8
- `app/Exceptions`: 7
- `app/Exports`: 5
- `app/Imports`: 4
- `app/Providers`: 3
- `app/OpenApi`: 2
- `app/Policies`: 2
- `app/Listeners`: 1
- `app/Observers`: 1

### resources/ (136)

- `resources/views`: 113
- `resources/js`: 21
- `resources/css`: 2

### database/ (145)

- `database/migrations`: 94
- `database/seeders`: 32
- `database/factories`: 18
- `database/.gitignore`: 1

### tests/ (560)

- `tests/Feature`: 407
- `tests/e2e`: 92
- `tests/Unit`: 34
- `tests/js`: 12
- `tests/Support`: 7
- `tests/fixtures`: 3
- `tests/contracts`: 2
- `tests/Fixtures`: 1
- `tests/Pest.php`: 1
- `tests/TestCase.php`: 1

### public/ (1334)

- `public/vendor`: 1288
- `public/icons`: 17
- `public/css`: 13
- `public/js`: 6
- `public/fonts`: 2
- `public/.htaccess`: 1
- `public/favicon.ico`: 1
- `public/favicon.svg`: 1
- `public/frankenphp-worker.php`: 1
- `public/index.php`: 1
- `public/logo-sidebar.svg`: 1
- `public/robots.txt`: 1
- `public/sw.js`: 1

### docs/ (96)

- `docs/contracts`: 52
- `docs/agents`: 15
- `docs/map-2446-screenshots`: 8
- `docs/map-2452-screenshots`: 8
- `docs/adr`: 3
- `docs/deployment`: 2
- `docs/operations`: 2
- `docs/README.md`: 1
- `docs/api`: 1
- `docs/contracts-conflicts.md`: 1
- `docs/contracts-inventory.md`: 1
- `docs/contracts-traceability.md`: 1
- `docs/runbooks`: 1

### config/ (25)

- `config/app.php`: 1
- `config/auth.php`: 1
- `config/backup.php`: 1
- `config/blade-heroicons.php`: 1
- `config/cache.php`: 1
- `config/cors.php`: 1
- `config/csp.php`: 1
- `config/database.php`: 1
- `config/excel.php`: 1
- `config/filesystems.php`: 1
- `config/help.php`: 1
- `config/livewire.php`: 1
- `config/logging.php`: 1
- `config/mail.php`: 1
- `config/map.php`: 1
- `config/mary.php`: 1
- `config/monitoring.php`: 1
- `config/permission.php`: 1
- `config/queue.php`: 1
- `config/sanctum.php`: 1
- `config/scramble.php`: 1
- `config/sentry.php`: 1
- `config/services.php`: 1
- `config/session.php`: 1
- `config/verify.php`: 1

### .github/ (32)

- `.github/skills`: 26
- `.github/workflows`: 3
- `.github/PULL_REQUEST_TEMPLATE.md`: 1
- `.github/codeql`: 1
- `.github/dependabot.yml`: 1

## composer require
- `php`
- `ext-zip`
- `amnuts/opcache-gui`
- `laravel/framework`
- `laravel/sanctum`
- `livewire/livewire`
- `maatwebsite/excel`
- `morilog/jalali`
- `robsontenorio/mary`
- `sentry/sentry-laravel`
- `spatie/laravel-permission`

## composer require-dev
- `dedoc/scramble`
- `fakerphp/faker`
- `fruitcake/laravel-debugbar`
- `infection/infection`
- `larastan/larastan`
- `laravel/boost`
- `laravel/pail`
- `laravel/pint`
- `laravel/tinker`
- `mockery/mockery`
- `nunomaduro/collision`
- `pestphp/pest`
- `pestphp/pest-plugin-laravel`
- `phpstan/phpstan`

## package.json dependencies


## package.json devDependencies
- `@eslint/js`
- `@playwright/test`
- `@tailwindcss/vite`
- `@types/node`
- `concurrently`
- `daisyui`
- `eslint`
- `eslint-config-prettier`
- `globals`
- `highcharts`
- `laravel-vite-plugin`
- `leaflet`
- `prettier`
- `tailwindcss`
- `typescript`
- `vite`
- `vitest`

## Stage 5 — documentation + dependency/config cleanup

- Docs updated to core reality (README EN/FA, AGENTS.md, install-guid.md, docs/README.md index, `docs/agents/*`, `references/*`); obsolete removed-module docs/sections deleted, including the assets/equipment contract. Contracts analysis/roadmap docs and ADR 0001 are historical and carry a core banner — their references to removed modules do not describe current core.
- Dependencies: no composer/npm package was provably used only by removed modules (all remaining packages have preserved-module or tooling usage; `temporal-polyfill` is a FullCalendar peer). Manifests unchanged, so no lockfile regeneration is needed.
- Config/env/workflows: no removed-module keys remained in `config/`, `.env*.example*`, `bootstrap/` or workflows (already cleaned in stages 1–4); only dead comment references in `test.yml` were trimmed. CI gates unchanged.
- `ExcelCell::escapeForCsv()` has no production caller but is covered by `ExcelFormulaEscapeTest`; kept and noted here rather than deleted with its tests.
- `docs/api/openapi.json` was NOT hand-edited; it still describes removed endpoints until regenerated with PHP (`composer openapi`) on a runner/CI.

## Stage 6 — Todo/calendar + daily-reports removal

- Todo/calendar removed completely: `/todo` + `/reports/todos` pages, `/api/todos*` + `/api/reports/todos`, Todo model/factory/seeder/migrations, `calendar` permission (roles `expert`/`user` kept, now zero-permission), `todos:read`/`todos:write` abilities, dashboard/profile/search/reports Todo surfaces, help section, and the `fullcalendar` + `temporal-polyfill` npm packages (lockfile regenerated).
- Daily-reports chain removed with it (its payload was only `open_todos`): `GenerateDailyReports` command, `GenerateDailyReportsJob`, `DailyReport` model, `daily_reports` migrations, the 06:00 schedule entry, and its backup-registry entry. Backup registry is now 22 tables.
- Periodic maintenance is NOT removed yet (next stage); `maintenance:generate-due` is a reporting stub until then because its only output was a Todo. Notifications stay (generic, Todo-free).
- `docs/api/openapi.json`: Todo paths/schema/tag removed programmatically (no PHP on the editing VM); regenerate with `composer openapi` on a runner and verify the diff is Todo-only before merge. `phpstan-baseline.neon`: entries for deleted files and vanished shared-file errors removed by hand; regenerate on a runner to verify.
- Historical inventories above (stages 1–5) still name todo files where they were part of those stages' records; they do not describe current core.

## Stage 7 — Periodic maintenance removal

- Periodic maintenance (نگهداری دوره‌ای) removed completely: `/maintenance` page (`maintenance.index`), `MaintenanceSchedule` model, `maintenance_schedules` migrations, `maintenance:generate-due` command + 03:00 schedule entry, `manage_maintenance` permission (seeder + `ApiAbilities::EXEMPTIONS`), help section, layout menu item, and the module contract doc. It was web-only: no API/OpenAPI surface.
- Backup registry is now 21 tables. Old backup archives containing `maintenance_schedules` will fail registry validation on restore.
- Kept (false friends): Laravel maintenance mode, the `redis-maintenance` queue connection (retention jobs), and retention wording. Generic notifications stay (removed next stage if the owner confirms).
- `phpstan-baseline.neon`: 5 entries for the deleted model/component removed by hand; regenerate on a runner to verify.

## Stage 8 — Generic notifications («اعلان‌های عمومی») removal

- Generic notifications removed completely: the `notifications` table + migrations, `Notification` model/factory, `NotificationService`, `SendNotificationJob`/`CleanNotificationsJob`, the in-app bell (`notifications.bell`, mounted from `theme-selector`), the notification API (`GET /api/notifications`, `GET /api/notifications/unread-count`, `POST /api/notifications/{id}/read`, `POST /api/notifications/read-all`) with its resource, the Tools-page notification cleanup/stats, and the browser-notification channel (settings toggle + test button, `public/sw.js` service worker, layout registration/listener). There was no separate announcement module, permission, policy or seeder to remove.
- Token abilities: `ApiAbilities::ALWAYS` is now `[]` — the notification abilities were the only unconditional ones, so tokens are minted with permission-derived abilities only (a plain user's token may carry an empty ability set); login/`/me` responses no longer list `notifications:read|write`. Existing tokens keep those abilities harmlessly; no route consumes them.
- Producers are log-only: `backup:create` (second consecutive failure) and `ops:check` (monitoring alerts) no longer deliver admin bell notifications; both keep their log emission and persisted state (`backup_runs` rows, `scheduler_heartbeats`, the backup page). No external paging/webhook channel was added.
- Backup registry is now 20 tables. Old backup archives containing a `notifications` table will fail registry validation on restore; deployments that already ran the deleted migrations keep an orphan `notifications` table (fresh-install core, same as earlier stages).
- `docs/contracts/api/notifications-and-delivery-v1.5.md` is kept as a historical/target document and marked superseded/removed in `docs/contracts-traceability.md`; other `docs/contracts/**` mentions are likewise historical and do not describe current core.
- Historical inventories above (stages 1–7) still name notification files where they were part of those stages' records; they do not describe current core.
