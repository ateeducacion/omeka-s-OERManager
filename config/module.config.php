<?php

/**
 * OERManager — configuración del módulo.
 *
 * ACL: la concede `Module::onBootstrap()` por privilegio, con la matriz de
 * `Permissions\ReaAcl` (TASK-067, ADR-0023): solo `rea_proponente`,
 * `rea_curador` y `global_admin`.
 */

namespace OERManager;

use Laminas\Router\Http\Segment;

return [
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
        // Core only renders its own ApiJsonModel; plain JsonModel needs this.
        'strategies' => [
            'ViewJsonStrategy',
        ],
    ],
    'controllers' => [
        'factories' => [
            Controller\Admin\IndexController::class => function ($container) {
                return new Controller\Admin\IndexController(
                    $container->get(Service\MasterViewQuery::class),
                    $container->get(Service\CurriculumSearch::class),
                    $container->get(Service\RecatalogService::class),
                    $container->get('Omeka\Logger'),
                    $container->get('Omeka\Settings'),
                    $container->get('Omeka\Job\Dispatcher'),
                    $container->get(Service\Ai\ProposalStore::class),
                    $container->get(Service\ComputedFilter::class),
                    $container->get(Service\ResourceTypeVocab::class),
                    // TASK-029: la configuración se rinde desde el controlador,
                    // no desde Module. El manager (y no la instancia) porque es
                    // quien invoca `init()` del formulario.
                    $container->get('FormElementManager'),
                    $container->get(Service\IntegrityChecker::class),
                    $container->get(Service\ItemPanelData::class),
                    $container->get(Service\Workflow\WorkflowService::class),
                    $container->get('Omeka\Acl'),
                    // TASK-028 rebanada 3b: gobernanza (apply/read) y el router
                    // de deshacer por ámbito, que reemplaza la llamada directa a
                    // RecatalogService::undo() en recatalog-undo.
                    $container->get(Service\GovernanceService::class),
                    $container->get(Service\Curation\UndoRouter::class),
                    // Estado/cancelación del propose IA: dueño leído de la
                    // entidad Job, no de la API de jobs (vetada a editor/reviewer).
                    $container->get(Service\Governance\BatchJobLookup::class),
                    // TASK-064: valida o detecta el conjunto del currículo al guardar.
                    $container->get(Service\Curriculum\CurriculumTerms::class),
                    // TASK-067: validates the REA site on save.
                    $container->get(Service\ReaSite::class),
                    // TASK-039: reasons to reject and to discard.
                    $container->get(Service\Workflow\ReasonVocabularies::class),
                    // TASK-070: «En cola» and «Sin campo obligatorio» as id sets.
                    $container->get(Service\IdConstraintResolver::class),
                    // TASK-011: the stored AI proposal (panel, removal hooks).
                    $container->get(Service\Ai\StoredProposals::class),
                    // TASK-078: set-visibility skips governed REA.
                    $container->get(Service\Workflow\ReaStateReader::class),
                    // TASK-069 (c): what is outside the «Currículo» site.
                    Service\Curriculum\CurriculumSite::forApi($container->get('Omeka\ApiManager')),
                    // TASK-092: options of the configuration page's drop-downs.
                    new Service\ConfigChoices(
                        $container->get('Omeka\ApiManager'),
                        $container->get('OERManager\Service\Governance\VocabEntries\Licence')
                    ),
                    // TASK-106: the wizard's duplicate warning, before publishing.
                    $container->get(Service\Wizard\DuplicateFinder::class),
                    $container->get(Service\Workflow\WorkflowNotifier::class),
                    $container->get(Service\Usage\UsageCounter::class)
                );
            },
            Controller\Site\UsageController::class => fn ($container) => new Controller\Site\UsageController(
                $container->get(Service\Usage\UsageCounter::class)
            ),
            Controller\Admin\StatsController::class => function ($container) {
                return new Controller\Admin\StatsController($container->get(Service\Stats\StatsReport::class));
            },
            // TASK-118: a lot and the integrity report, without a console.
            Controller\Admin\ImportController::class => fn ($container) => new Controller\Admin\ImportController(
                $container->get(Service\Governance\BatchJobLookup::class),
                $container->get('Omeka\Job\Dispatcher'),
                $container->get('Omeka\ApiManager'),
                $container->get(Service\ReaSite::class),
                $container->get('Omeka\Logger')
            ),
            Controller\Admin\IntegrityController::class => fn ($container) => new Controller\Admin\IntegrityController(
                $container->get(Service\Governance\BatchJobLookup::class),
                $container->get('Omeka\Job\Dispatcher'),
                new Service\Stats\CsvExport(),
                $container->get('Omeka\Logger')
            ),
            Controller\Admin\GovernanceBatchController::class => function ($container) {
                return new Controller\Admin\GovernanceBatchController(
                    $container->get(Service\Governance\BatchSelection::class),
                    $container->get(Service\Governance\BatchPlanStore::class),
                    $container->get(Service\GovernanceService::class),
                    $container->get('Omeka\Job\Dispatcher'),
                    $container->get(Service\Ai\ProposalStore::class),
                    $container->get('Omeka\Logger'),
                    $container->get(Service\Governance\BatchJobLookup::class),
                    $container->get('Omeka\Acl'),
                    $container->get(Service\RecatalogService::class)
                );
            },
            // TASK-077: the guided wizard to add a REA.
            Controller\Admin\ReaWizardController::class => function ($container) {
                $api = $container->get('Omeka\ApiManager');
                $settings = $container->get('Omeka\Settings');
                return new Controller\Admin\ReaWizardController(
                    $container->get(Service\Wizard\ReaWizardSave::class),
                    $container->get(Service\Wizard\WizardUploadStore::class),
                    new Service\Wizard\MediaMetadataReader(),
                    $container->get(Service\Wizard\DuplicateFinder::class),
                    $container->get(Service\GovernanceService::class),
                    $container->get(Service\Workflow\WorkflowService::class),
                    $settings,
                    $container->get('Omeka\Logger'),
                    // The REA template's properties, or null without a readable one.
                    static function () use ($api, $settings): ?array {
                        $id = Service\GovernanceSettings::parseId(
                            $settings->get(Service\GovernanceSettings::REA_TEMPLATE_ID)
                        );
                        if (null === $id) {
                            return null;
                        }
                        try {
                            $template = $api->read('resource_templates', $id)->getContent();
                        } catch (\Exception $e) {
                            return null;
                        }
                        $properties = [];
                        foreach ($template->resourceTemplateProperties() as $templateProperty) {
                            $property = $templateProperty->property();
                            $properties[] = [
                                'term' => (string) $property->term(),
                                'label' => (string) $property->label(),
                                'alternateLabel' => $templateProperty->alternateLabel(),
                                'required' => (bool) $templateProperty->isRequired(),
                                'dataTypes' => array_values((array) $templateProperty->dataTypes()),
                            ];
                        }
                        return $properties;
                    },
                    // Entries of a CustomVocab, by id: terms, URIs or the items of an item set.
                    static function (int $id) use ($api): array {
                        $vocab = $api->read('custom_vocabs', $id)->getContent();
                        return Service\Wizard\ReaWizardSchema::vocabOptions($vocab->type(), $vocab->listValues());
                    },
                    static fn (int $id): bool => $container->get(Service\Workflow\ReaStateReader::class)->item($id)
                        ->governed($container->get(Service\ReaSite::class)->governingSiteId()),
                    null,
                    // TASK-080: the anchoring a `.elpx` declares, resolved as the user against `cur:`.
                    Service\Wizard\DeclaredAnchoring::forApi(
                        $api,
                        $container->get(Service\Curriculum\CurriculumTerms::class)
                    ),
                    // TASK-109: whether Omeka has the property of a descriptive field.
                    static fn (string $term): bool =>
                        [] !== $api->search('properties', ['term' => $term])->getContent(),
                    $container->get(Service\Workflow\WorkflowNotifier::class)
                );
            },
            // TASK-011: batch AI proposal.
            Controller\Admin\AiBatchController::class => function ($container) {
                return new Controller\Admin\AiBatchController(
                    $container->get(Service\Governance\BatchSelection::class),
                    $container->get(Service\Ai\BatchProposeEligibility::class),
                    $container->get('Omeka\Job\Dispatcher'),
                    $container->get(Service\Ai\ProposalStore::class),
                    $container->get('Omeka\Logger'),
                    $container->get(Service\Governance\BatchJobLookup::class),
                    $container->get('Omeka\Settings')
                );
            },
        ],
    ],
    'service_manager' => [
        'invokables' => [
            Service\ItemPanelData::class => Service\ItemPanelData::class,
            // Stateless guard (TASK-067); WorkflowScope holds the per-item scope of a transition.
            Service\Workflow\StatusGuard::class => Service\Workflow\StatusGuard::class,
            Service\Workflow\WorkflowScope::class => Service\Workflow\WorkflowScope::class,
            // Patrón de filtros computados (ADR-0013, D4).
            Service\ComputedFilter::class => Service\ComputedFilter::class,
            // Catalogación IA (TASK-010): núcleo puro sin dependencias.
            Service\Ai\PromptBuilder::class => Service\Ai\PromptBuilder::class,
            Service\Ai\ResponseParser::class => Service\Ai\ResponseParser::class,
            Service\Ai\EvaluationScorer::class => Service\Ai\EvaluationScorer::class,
            // Estadísticas (TASK-006): agregadores puros sin dependencias.
            Service\Stats\DimensionFacts::class => Service\Stats\DimensionFacts::class,
            Service\Stats\DimensionCounter::class => Service\Stats\DimensionCounter::class,
            Service\Stats\DimensionCrosser::class => Service\Stats\DimensionCrosser::class,
            Service\Stats\CompletenessAggregator::class => Service\Stats\CompletenessAggregator::class,
            Service\Stats\CsvExport::class => Service\Stats\CsvExport::class,
        ],
        'factories' => [
            Service\MasterViewQuery::class => function ($container) {
                return new Service\MasterViewQuery($container->get('Omeka\ApiManager'));
            },
            // TASK-070: «Sin campo obligatorio» in the master view.
            Service\ReaTemplateFields::class => function ($container) {
                return new Service\ReaTemplateFields(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Settings')
                );
            },
            Service\IdConstraintResolver::class => function ($container) {
                return new Service\IdConstraintResolver(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\MasterViewQuery::class),
                    $container->get(Service\ReaTemplateFields::class)
                );
            },
            // ADR-0020 / slice 3b (TASK-028): la regla license_not_in_vocab necesita
            // saber si la licencia pertenece al vocabulario configurado. Reusa el
            // MISMO VocabEntries que ya lee el setting y degrada a null si no
            // resuelve (Task 5): duplicar esa lectura aquí bifurcaría la
            // degradación que la clase centraliza.
            Service\IntegrityChecker::class => function ($container) {
                return new Service\IntegrityChecker(
                    $container->get('OERManager\Service\Governance\VocabEntries\Licence'),
                    // TASK-064 slice 5: retired-set ids for «REA linked to a retired term».
                    $container->get(Service\Curriculum\CurriculumTerms::class),
                    // TASK-067: «REA sin sitio REA», one id-only search per request.
                    $container->get(Service\ReaSite::class),
                    // Owner, 2026-12-21: the REA template's required fields, template or not.
                    $container->get(Service\ReaTemplateFields::class)
                );
            },
            Service\Workflow\ReaStateReader::class => fn ($container) => new Service\Workflow\ReaStateReader(
                $container->get('Omeka\Connection')
            ),
            // ADR-0039: the curriculum is read only for the REA roles.
            Service\Curriculum\CurriculumProtection::class => fn ($container) =>
                new Service\Curriculum\CurriculumProtection($container->get('Omeka\Settings')),
            // ADR-0026 layer 1. The actor is resolved on every call, not now:
            // the ACL is built at bootstrap, before login.
            Permissions\ReaWriteAssertion::class => fn ($container) => new Permissions\ReaWriteAssertion(
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class),
                $container->get(Service\Workflow\WorkflowScope::class),
                Service\Workflow\Actor::resolver($container->get('Omeka\AuthenticationService')),
                $container->get(Service\Curriculum\CurriculumProtection::class)
            ),
            // ADR-0026 layer 2, for every role.
            Listener\ReaWriteGate::class => fn ($container) => new Listener\ReaWriteGate(
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class),
                $container->get(Service\Workflow\WorkflowScope::class),
                Service\Workflow\Actor::resolver($container->get('Omeka\AuthenticationService')),
                $container->get(Service\Curriculum\CurriculumProtection::class),
                $container->get('Omeka\Logger')
            ),
            // ADR-0026 layer 3, on api.hydrate.post.
            Listener\ReaWriteGuard::class => fn ($container) => new Listener\ReaWriteGuard(
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class),
                $container->get(Service\Workflow\WorkflowScope::class),
                Service\Workflow\Actor::resolver($container->get('Omeka\AuthenticationService')),
                fn (int $id) => $container->get('Omeka\EntityManager')->getReference(\Omeka\Entity\Site::class, $id),
                $container->get(Service\Curriculum\CurriculumProtection::class),
                $container->get('Omeka\Logger')
            ),
            // `oermanager_governed=1` on item searches (spec §10).
            // TASK-107: site permissions that come with a REA role.
            Listener\ReaTeamAccess::class => fn ($container) => new Listener\ReaTeamAccess(
                $container->get('Omeka\Connection'),
                static fn (): ?int => Service\GovernanceSettings::parseId(
                    $container->get('Omeka\Settings')->get(Service\ReaSite::SETTING)
                ),
                static fn (): ?int => Service\GovernanceSettings::parseId(
                    $container->get('Omeka\Settings')->get(Service\Curriculum\CurriculumSite::SETTING)
                ),
                static function (array $titles, bool $opened) use ($container): void {
                    if (!$container->get('Omeka\Status')->isAdminRequest()) {
                        return;
                    }
                    (new \Omeka\Mvc\Controller\Plugin\Messenger())->addSuccess(sprintf(
                        $container->get('MvcTranslator')->translate($opened
                            ? 'Con el perfil, la persona ya tiene permiso en: %s.' // @translate
                            : 'Al dejar el perfil, la persona ya no tiene permiso en: %s.'), // @translate
                        implode(', ', $titles)
                    ));
                }
            ),
            Listener\GovernedSearch::class => fn ($container) => new Listener\GovernedSearch(
                $container->get(Service\ReaSite::class),
                fn () => $container->get(Service\Curation\CurationWriter::class)->propertyId('curation:status')
            ),
            Service\ReaSite::class => function ($container) {
                return new Service\ReaSite(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Settings'),
                    // The governing site is read with SQL: the ACL assertion asks inside isAllowed().
                    $container->get('Omeka\Connection')
                );
            },
            // Estadísticas (TASK-006): catálogo completo vía ApiManager.
            // The statistics, shared by StatsController and the oer:stats-export command.
            Service\Stats\StatsReport::class => function ($container) {
                return new Service\Stats\StatsReport(
                    $container->get(Service\Stats\CatalogSnapshot::class),
                    $container->get(Service\Stats\DimensionFacts::class),
                    $container->get(Service\Stats\DimensionCounter::class),
                    $container->get(Service\Stats\DimensionCrosser::class),
                    $container->get(Service\Stats\CompletenessAggregator::class),
                    $container->get(Service\Stats\CsvExport::class),
                    $container->get(Service\IntegrityChecker::class),
                    $container->get(Service\Stats\CurriculumOutline::class),
                    new Service\Stats\WorkflowEventReader(
                        static fn (string $sql, array $params): array => $container->get('Omeka\Connection')
                            ->fetchAllAssociative($sql, $params)
                    ),
                    $container->get(Service\Usage\UsageCounter::class)
                );
            },
            Service\Stats\CatalogSnapshot::class => function ($container) {
                return new Service\Stats\CatalogSnapshot($container->get('Omeka\ApiManager'));
            },
            // TASK-047: stages, courses and subjects of the curriculum, read-only
            // (on the cur: model since TASK-064 slice 5).
            Service\Stats\CurriculumOutline::class => function ($container) {
                return new Service\Stats\CurriculumOutline(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Curriculum\CurriculumTerms::class)
                );
            },
            // Vocabulario de tipos de recurso (D1). Dependencia BLANDA de
            // CustomVocab: no se declara en module.ini; si no está, degrada.
            Service\ResourceTypeVocab::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $api = $container->get('Omeka\ApiManager');
                return new Service\ResourceTypeVocab(
                    Service\GovernanceSettings::parseId(
                        $settings->get(Service\GovernanceSettings::RESOURCE_TYPE_VOCAB_ID)
                    ),
                    static function (int $id) use ($api): array {
                        return $api->read('custom_vocabs', $id)->getContent()->listValues();
                    }
                );
            },
            // Vocabulario de licencias (dcterms:license, ADR-0019). Dependencia BLANDA
            // de CustomVocab, igual que el de tipos de recurso: si no resuelve,
            // VocabEntries::uris() devuelve null (no []) y quien lo consuma lo trata
            // como «no hay vocabulario con el que juzgar pertenencia», no como «vacío».
            'OERManager\Service\Governance\VocabEntries\Licence' => function ($container) {
                $settings = $container->get('Omeka\Settings');
                return new Service\Governance\VocabEntries(
                    Service\GovernanceSettings::parseId(
                        $settings->get(Service\GovernanceSettings::LICENCE_VOCAB_ID)
                    ),
                    new Service\Governance\CustomVocabEntries($container->get('Omeka\ApiManager'))
                );
            },
            // TASK-039: the reasons to reject and to discard, each from its own
            // term CustomVocab, read by the id in its setting. Soft dependency:
            // without a usable vocabulary the reason is free text.
            Service\Workflow\ReasonVocabularies::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $reader = new Service\Governance\CustomVocabTerms($container->get('Omeka\ApiManager'));
                $vocab = static fn (string $key) => new Service\Governance\VocabEntries(
                    Service\GovernanceSettings::parseId($settings->get($key)),
                    $reader
                );
                return new Service\Workflow\ReasonVocabularies(
                    $vocab(Service\GovernanceSettings::REJECT_REASON_VOCAB_ID),
                    $vocab(Service\GovernanceSettings::DISCARD_REASON_VOCAB_ID)
                );
            },
            // Vocabulario de organismos editores (dcterms:publisher, RF-015). El
            // módulo no lo crea: es un CustomVocab que el admin da de alta y apunta
            // por id desde el setting, igual que el resto de vocabularios blandos.
            'OERManager\Service\Governance\VocabEntries\Publisher' => function ($container) {
                $settings = $container->get('Omeka\Settings');
                return new Service\Governance\VocabEntries(
                    Service\GovernanceSettings::parseId(
                        $settings->get(Service\GovernanceSettings::PUBLISHER_VOCAB_ID)
                    ),
                    new Service\Governance\CustomVocabEntries($container->get('Omeka\ApiManager'))
                );
            },
            // TASK-095: the types the curator chooses from in the drawer.
            'OERManager\Service\Governance\VocabEntries\ResourceType' => function ($container) {
                return new Service\Governance\VocabEntries(
                    Service\GovernanceSettings::parseId(
                        $container->get('Omeka\Settings')->get(Service\GovernanceSettings::RESOURCE_TYPE_VOCAB_ID)
                    ),
                    new Service\Governance\CustomVocabEntries($container->get('Omeka\ApiManager'))
                );
            },
            // Currículo con el modelo cur: (TASK-064, ADR-0022): conjunto del
            // currículo, retirados y clases, resueltos una vez por petición.
            // TASK-076. The property id is looked up once; the entity is a
            // fresh reference on each call, so it is always managed.
            Service\Curriculum\DerivedSubjectWriter::class => function ($container) {
                $propertyId = null;
                return new Service\Curriculum\DerivedSubjectWriter(
                    static function () use ($container, &$propertyId): ?object {
                        if (null === $propertyId) {
                            $found = $container->get('Omeka\ApiManager')->search('properties', [
                                'term' => Service\Curriculum\DerivedSubjectWriter::TERM,
                            ])->getContent();
                            $propertyId = $found ? (int) reset($found)->id() : 0;
                        }
                        if ($propertyId <= 0) {
                            return null;
                        }
                        return $container->get('Omeka\EntityManager')
                            ->getReference(\Omeka\Entity\Property::class, $propertyId);
                    },
                    static fn (): object => new \Omeka\Entity\Value()
                );
            },
            // TASK-085: the REA seal, derived like the subject above.
            Service\Seal\ReaSealWriter::class => function ($container) {
                $propertyId = null;
                return new Service\Seal\ReaSealWriter(
                    static function () use ($container, &$propertyId): ?object {
                        if (null === $propertyId) {
                            $found = $container->get('Omeka\ApiManager')->search('properties', [
                                'term' => Service\Seal\ReaSeal::TERM,
                            ])->getContent();
                            $propertyId = $found ? (int) reset($found)->id() : 0;
                        }
                        if ($propertyId <= 0) {
                            return null;
                        }
                        return $container->get('Omeka\EntityManager')
                            ->getReference(\Omeka\Entity\Property::class, $propertyId);
                    },
                    static fn (): object => new \Omeka\Entity\Value()
                );
            },
            Service\Curriculum\CurriculumTerms::class => function ($container) {
                return new Service\Curriculum\ApiCurriculumTerms(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Settings')
                );
            },
            // Re-catalogador (TASK-004, RF-004/RF-005).
            Service\CurriculumSearch::class => function ($container) {
                return new Service\CurriculumSearch(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Settings'),
                    $container->get(Service\Curriculum\CurriculumTerms::class)
                );
            },
            Service\Curation\CurationWriter::class => function ($container) {
                return new Service\Curation\CurationWriter($container->get('Omeka\ApiManager'));
            },
            Service\RecatalogService::class => function ($container) {
                return new Service\RecatalogService(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Settings'),
                    $container->get(Service\Curation\CurationWriter::class),
                    $container->get(Service\Curriculum\CurriculumTerms::class)
                );
            },
            // TASK-112: beside Omeka's files, the one folder every installation keeps.
            Service\Usage\UsageStore::class => function ($container) {
                $files = $container->get('Config')['file_store']['local']['base_path'] ?? null;
                return new Service\Usage\UsageStore(($files ?: OMEKA_PATH . '/files') . '/oermanager-usage');
            },
            Service\Usage\UsageCounter::class => fn ($container) => new Service\Usage\UsageCounter(
                $container->get('Omeka\Settings'),
                $container->get(Service\Usage\UsageStore::class),
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class)
            ),
            // TASK-110: e-mail notices, with Omeka's own mailer.
            Service\Workflow\WorkflowNotifier::class => function ($container) {
                $url = $container->get('ViewHelperManager')->get('Url');
                $canonical = ['force_canonical' => true];
                return new Service\Workflow\WorkflowNotifier(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Settings'),
                    static function (string $to, string $subject, string $body) use ($container): void {
                        $mailer = $container->get('Omeka\Mailer');
                        $message = $mailer->createMessage([
                            'encoding' => 'UTF-8', 'to' => $to, 'subject' => $subject, 'body' => $body,
                        ]);
                        // A plain body says no charset by itself, and the accents would depend on the reader.
                        $message->getHeaders()->addHeaders([
                            'MIME-Version' => '1.0',
                            'Content-Type' => 'text/plain; charset=UTF-8',
                            'Content-Transfer-Encoding' => '8bit',
                        ]);
                        $mailer->send($message);
                    },
                    static fn (string $text): string => $container->get('MvcTranslator')->translate($text),
                    static function (string $kind, $item) use ($container, $url, $canonical): ?string {
                        if ('public' !== $kind) {
                            return $url('admin/oer-manager', 'queue' === $kind ? [] : ['action' => 'my-proposals'], [
                                'query' => 'queue' === $kind ? ['status' => 'proposed'] : [],
                            ] + $canonical);
                        }
                        $site = $item->sites()[$container->get(Service\ReaSite::class)->governingSiteId()] ?? null;
                        return null !== $site && $site->isPublic()
                            ? (string) $item->siteUrl($site->slug(), true)
                            : null;
                    },
                    static fn (\Throwable $e) => $container->get('Omeka\Logger')
                        ->err('OERManager workflow notice: ' . get_class($e))
                );
            },
            // «Cola (N)» (TASK-067): two COUNT-only searches.
            Service\Workflow\QueueCounter::class => function ($container) {
                return new Service\Workflow\QueueCounter(
                    $container->get(Service\MasterViewQuery::class),
                    $container->get('Omeka\ApiManager')
                );
            },
            Service\Workflow\WorkflowService::class => function ($container) {
                // TASK-067: the status value is annotated (who and when, ADR-0002)
                // with the re-cataloguer's writer, and written by its targeted commit.
                return new Service\Workflow\WorkflowService(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Curation\CurationWriter::class),
                    $container->get(Service\Workflow\WorkflowScope::class)
                );
            },
            // Gobernanza (TASK-028 slice 3b, RF-015): lee y escribe las cinco
            // properties de gobernanza por el mismo CurationWriter que el
            // re-catalogador, con los dos VocabEntries blandos (licencia,
            // editor) ya registrados más arriba.
            Service\GovernanceService::class => function ($container) {
                return new Service\GovernanceService(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Curation\CurationWriter::class),
                    $container->get('OERManager\Service\Governance\VocabEntries\Licence'),
                    $container->get('OERManager\Service\Governance\VocabEntries\Publisher'),
                    $container->get('Omeka\Settings'),
                    $container->get(Service\Workflow\WorkflowScope::class),
                    $container->get('OERManager\Service\Governance\VocabEntries\ResourceType')
                );
            },
            // TASK-072: what oer:import-lot asks the catalogue (read only) and fetches from the network.
            Service\Import\OmekaLotLookup::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                return new Service\Import\OmekaLotLookup(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Curriculum\CurriculumTerms::class),
                    $container->get('OERManager\Service\Governance\VocabEntries\Licence'),
                    $container->get(Service\ResourceTypeVocab::class),
                    Service\GovernanceSettings::parseId(
                        $settings->get(Service\GovernanceSettings::RESOURCE_TYPE_VOCAB_ID)
                    ),
                    Service\GovernanceSettings::parseId($settings->get(Service\CurriculumSearch::AXIS_SETTING))
                );
            },
            // A factory: the owner (oer:import-lot --as) is known only when the command runs.
            Service\Import\LotImporter::FACTORY => function ($container) {
                return static fn (int $ownerId): Service\Import\LotImporter => new Service\Import\LotImporter(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Curation\CurationWriter::class),
                    $container->get(Service\GovernanceService::class),
                    $container->get(Service\RecatalogService::class),
                    $container->get(Service\Workflow\WorkflowService::class),
                    $container->get(Service\IntegrityChecker::class),
                    $container->get(Service\Import\OmekaLotLookup::class),
                    $container->get(Service\Import\OmekaLotFetcher::class),
                    $ownerId,
                    Service\GovernanceSettings::parseId(
                        $container->get('Omeka\Settings')->get(Service\GovernanceSettings::REA_TEMPLATE_ID)
                    ),
                    static function (int $id) use ($container): void {
                        $container->get(Service\ReaSite::class)->forget();
                        $entityManager = $container->get('Omeka\EntityManager');
                        $item = $entityManager->find(\Omeka\Entity\Item::class, $id);
                        if (null !== $item) {
                            $entityManager->refresh($item);
                        }
                    }
                );
            },
            Service\Import\OmekaLotFetcher::class => function ($container) {
                $config = $container->get('Config');
                $auth = $container->get('Omeka\AuthenticationService');
                return new Service\Import\OmekaLotFetcher(
                    static fn () => $container->get('Omeka\HttpClient'),
                    $container->get('Omeka\File\TempFileFactory'),
                    $container->get(Service\Wizard\WizardUploadStore::class),
                    static function () use ($auth): ?int {
                        $identity = $auth->getIdentity();
                        return $identity ? (int) $identity->getId() : null;
                    },
                    $container->get('Omeka\EntityManager'),
                    $container->get('Omeka\ApiManager'),
                    [
                        'allowed_media_types' => $config['api_assets']['allowed_media_types'] ?? [],
                        'allowed_extensions' => $config['api_assets']['allowed_extensions'] ?? [],
                    ],
                    (array) ($config['http_client'] ?? [])
                );
            },
            // Deshacer por ámbito (TASK-028 rebanada 3b): el ledger compartido
            // (ADR-0020) mezcla eventos de re-catalogación y de gobernanza; el
            // router lee el ámbito del propio evento y delega en el servicio
            // que sabe revertirlo.
            Service\Curation\UndoRouter::class => function ($container) {
                return new Service\Curation\UndoRouter(
                    $container->get(Service\RecatalogService::class),
                    $container->get(Service\GovernanceService::class)
                );
            },
            // Lote de gobernanza (TASK-028 slice 4): conjunto objetivo y planes.
            Service\Governance\BatchSelection::class => function ($container) {
                return new Service\Governance\BatchSelection(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\MasterViewQuery::class),
                    $container->get(Service\IntegrityChecker::class),
                    // TASK-070: a batch from «En cola» acts on the queue only.
                    $container->get(Service\IdConstraintResolver::class)
                );
            },
            // Dueño, clase y estado del Job de lote, leídos de la entidad: la
            // API de jobs no deja leerlos a editor/reviewer en Omeka 4.2.
            Service\Governance\BatchJobLookup::class => function ($container) {
                return new Service\Governance\BatchJobLookup($container->get('Omeka\EntityManager'));
            },
            Service\Governance\BatchPlanStore::class => function () {
                return new Service\Governance\BatchPlanStore(
                    sys_get_temp_dir() . '/oer-manager-batch-plans'
                );
            },

            // --- Catalogación IA-assistida (TASK-010, 4b) ---
            // Transporte HTTP del LLM (envuelve Laminas\Http\Client; sin SSRF).
            Service\Llm\HttpTransportInterface::class => function () {
                return new Service\Llm\LaminasHttpTransport();
            },
            // Cliente LLM activo según el proveedor configurado (ADR-0008).
            Service\Llm\LlmClientInterface::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $transport = $container->get(Service\Llm\HttpTransportInterface::class);
                $config = [
                    'api_key' => (string) $settings->get(Service\Llm\LlmSettings::API_KEY, ''),
                    'model' => (string) $settings->get(Service\Llm\LlmSettings::MODEL, ''),
                    'base_url' => (string) $settings->get(Service\Llm\LlmSettings::BASE_URL, ''),
                    // TASK-068: OpenRouter reasoning effort ('' = off).
                    'reasoning_effort' => Service\Llm\LlmSettings::parseReasoningEffort(
                        $settings->get(Service\Llm\LlmSettings::REASONING_EFFORT)
                    ),
                ];
                $provider = (string) $settings->get(
                    Service\Llm\LlmSettings::PROVIDER,
                    Service\Llm\LlmSettings::PROVIDER_ANTHROPIC
                );
                if (Service\Llm\LlmSettings::PROVIDER_OPENAI === $provider) {
                    return new Service\Llm\OpenAiCompatibleClient($transport, $config);
                }
                return new Service\Llm\AnthropicClient($transport, $config);
            },
            // Resolutor de términos (enumera candidatos acotados, adapta CurriculumSearch).
            Service\Ai\TermResolverInterface::class => function ($container) {
                return new Service\Ai\CurriculumTermResolver($container->get(Service\CurriculumSearch::class));
            },
            // Fuente de medios locales del item (sin URLs remotas).
            Service\Content\MediaSourceInterface::class => function ($container) {
                return new Service\Content\OmekaMediaSource(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\File\Store')
                );
            },
            // Extractor de contenido con el tope de tokens configurado (≈ chars/4).
            Service\Content\ContentExtractor::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $cap = (int) $settings->get(
                    Service\Llm\LlmSettings::CONTENT_TOKEN_CAP,
                    Service\Llm\LlmSettings::DEFAULT_CONTENT_TOKEN_CAP
                );
                return new Service\Content\ContentExtractor(['max_total_chars' => max(2000, $cap * 4)]);
            },
            // Perfil de inferencia compartido (paridad entre proveedores): el mismo
            // max_tokens + temperature en TODOS los pasos y por ambos adaptadores;
            // temperatura vacía = no enviar (default del proveedor).
            Service\Ai\CurricularClassifier::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $rerankModel = trim((string) $settings->get(Service\Llm\LlmSettings::RERANK_MODEL, ''));
                $reranker = '' === $rerankModel ? null : new Service\Ai\LlmLeafReranker(
                    new Service\Llm\OpenAiCompatibleClient($container->get(Service\Llm\HttpTransportInterface::class), [
                        'api_key' => (string) $settings->get(Service\Llm\LlmSettings::API_KEY, ''),
                        'model' => $rerankModel,
                        'base_url' => (string) $settings->get(Service\Llm\LlmSettings::BASE_URL, ''),
                        'reasoning_effort' => Service\Llm\LlmSettings::parseReasoningEffort(
                            $settings->get(Service\Llm\LlmSettings::RERANK_REASONING_EFFORT)
                        ),
                    ]),
                    $container->get(Service\Ai\PromptBuilder::class),
                    $container->get(Service\Ai\ResponseParser::class),
                    Service\Llm\OpenAiCompatibleClient::REASONING_MIN_MAX_TOKENS
                );
                return new Service\Ai\CurricularClassifier(
                    $container->get(Service\Llm\LlmClientInterface::class),
                    $container->get(Service\Ai\TermResolverInterface::class),
                    $container->get(Service\Ai\PromptBuilder::class),
                    $container->get(Service\Ai\ResponseParser::class),
                    Service\Llm\LlmSettings::parseMaxTokens($settings->get(Service\Llm\LlmSettings::MAX_TOKENS)),
                    Service\Llm\LlmSettings::parseTemperature($settings->get(Service\Llm\LlmSettings::TEMPERATURE)),
                    // TASK-062: Jev elige saberes y criterios solo si está activado (off por defecto).
                    $settings->get(Service\Llm\LlmSettings::DECISION_ENABLED)
                        ? new Service\Ai\JevLeafSelector(
                            new Service\Llm\OpenRouterDecisionClient(
                                $container->get(Service\Llm\HttpTransportInterface::class),
                                [
                                    'api_key' => (string) $settings->get(Service\Llm\LlmSettings::API_KEY, ''),
                                    'model' => (string) ($settings->get(Service\Llm\LlmSettings::DECISION_MODEL)
                                        ?: Service\Llm\LlmSettings::DEFAULT_DECISION_MODEL),
                                    'base_url' => (string) $settings->get(Service\Llm\LlmSettings::BASE_URL, ''),
                                ]
                            ),
                            $container->get(Service\Ai\PromptBuilder::class),
                            Service\Llm\LlmSettings::parseDecisionThreshold(
                                $settings->get(Service\Llm\LlmSettings::DECISION_THRESHOLD)
                            ),
                            200,
                            Service\Llm\LlmSettings::decisionCaps(
                                $settings->get(Service\Llm\LlmSettings::DECISION_MAX_TEACHES),
                                $settings->get(Service\Llm\LlmSettings::DECISION_MAX_ASSESSES)
                            ),
                            // TASK-068: an LLM re-orders Jev's 20 most likely (none when empty).
                            $reranker
                        )
                        : null
                );
            },
            Service\Ai\TagClassifier::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                return new Service\Ai\TagClassifier(
                    $container->get(Service\Llm\LlmClientInterface::class),
                    $container->get(Service\Ai\TermResolverInterface::class),
                    $container->get(Service\Ai\PromptBuilder::class),
                    $container->get(Service\Ai\ResponseParser::class),
                    Service\Llm\LlmSettings::parseMaxTokens($settings->get(Service\Llm\LlmSettings::MAX_TOKENS)),
                    Service\Llm\LlmSettings::parseTemperature($settings->get(Service\Llm\LlmSettings::TEMPERATURE))
                );
            },
            // Cliente LLM de extracción (barato, vision-capable; ADR-0011). Reusa
            // el mismo proveedor/endpoint/clave/transporte que el clasificador, con
            // EXTRACTION_MODEL (si está vacío, cae a MODEL). Clave de servicio propia:
            // convive con el cliente del clasificador (LlmClientInterface).
            'OERManager\Llm\ExtractionClient' => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $transport = $container->get(Service\Llm\HttpTransportInterface::class);
                $model = (string) $settings->get(Service\Llm\LlmSettings::EXTRACTION_MODEL, '');
                if ('' === $model) {
                    $model = (string) $settings->get(Service\Llm\LlmSettings::MODEL, '');
                }
                $config = [
                    'api_key' => (string) $settings->get(Service\Llm\LlmSettings::API_KEY, ''),
                    'model' => $model,
                    'base_url' => (string) $settings->get(Service\Llm\LlmSettings::BASE_URL, ''),
                    'reasoning_effort' => Service\Llm\LlmSettings::parseReasoningEffort(
                        $settings->get(Service\Llm\LlmSettings::REASONING_EFFORT)
                    ),
                ];
                $provider = (string) $settings->get(
                    Service\Llm\LlmSettings::PROVIDER,
                    Service\Llm\LlmSettings::PROVIDER_ANTHROPIC
                );
                if (Service\Llm\LlmSettings::PROVIDER_OPENAI === $provider) {
                    return new Service\Llm\OpenAiCompatibleClient($transport, $config);
                }
                return new Service\Llm\AnthropicClient($transport, $config);
            },
            // Destilador fiel (ADR-0011): ficha del recurso con el modelo de extracción.
            Service\Ai\ContextDistiller::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                return new Service\Ai\ContextDistiller(
                    $container->get('OERManager\Llm\ExtractionClient'),
                    $container->get(Service\Ai\PromptBuilder::class),
                    Service\Llm\LlmSettings::parseMaxTokens($settings->get(Service\Llm\LlmSettings::MAX_TOKENS)),
                    Service\Llm\LlmSettings::parseTemperature($settings->get(Service\Llm\LlmSettings::TEMPERATURE))
                );
            },
            // Extractor de visión (ADR-0011): top-N imágenes + rescate de PDF escaneado
            // con el modelo de extracción. Apagado por defecto (VISION_ENABLED off):
            // egress de binarios a un tercero. El gating por capacidad del proveedor lo
            // resuelve el propio extractor (supportsImages()/supportsPdf()).
            Service\Content\MediaVisionExtractor::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                return new Service\Content\MediaVisionExtractor(
                    $container->get('OERManager\Llm\ExtractionClient'),
                    $container->get(Service\Ai\PromptBuilder::class),
                    (bool) $settings->get(Service\Llm\LlmSettings::VISION_ENABLED, false),
                    (int) $settings->get(
                        Service\Llm\LlmSettings::VISION_MAX_IMAGES,
                        Service\Llm\LlmSettings::DEFAULT_VISION_MAX_IMAGES
                    ),
                    maxTokens: Service\Llm\LlmSettings::parseMaxTokens(
                        $settings->get(Service\Llm\LlmSettings::MAX_TOKENS)
                    ),
                    temperature: Service\Llm\LlmSettings::parseTemperature(
                        $settings->get(Service\Llm\LlmSettings::TEMPERATURE)
                    ),
                    // Tope de envío del BINARIO del PDF (camino de respaldo): solo
                    // gobierna el bloque `document` nativo, que ya casi no se usa
                    // porque el PDF viaja rasterizado (TASK-026).
                    maxPdfBytes: Service\Llm\LlmSettings::parseVisionMaxPdfBytes(
                        $settings->get(Service\Llm\LlmSettings::VISION_MAX_PDF_BYTES)
                    ),
                    rasterizer: $container->get(Service\Content\PdfRasterizerInterface::class)
                );
            },
            // Rasterizador de PDF (TASK-026): convierte las primeras páginas en JPEG
            // con el mismo Imagick que usa Omeka para las derivadas. Sin la extensión
            // devuelve vacío y la visión cae al camino nativo del proveedor.
            Service\Content\PdfRasterizerInterface::class => function () {
                return new Service\Content\ImagickPdfRasterizer();
            },
            Service\Ai\AiCataloguer::class => function ($container) {
                return new Service\Ai\AiCataloguer(
                    $container->get(Service\Content\ContentExtractor::class),
                    $container->get(Service\Content\MediaVisionExtractor::class),
                    $container->get(Service\Ai\ContextDistiller::class),
                    $container->get(Service\Ai\CurricularClassifier::class),
                    $container->get(Service\Ai\TagClassifier::class)
                );
            },
            // Ensambla itemId → payload del navegador; lo reutiliza el AiProposeJob
            // en 2º plano (TASK-020).
            Service\Ai\ProposeRunner::class => function ($container) {
                // ADR-0029: the anchoring an eXeLearning package declares replaces the curricular AI step.
                return new Service\Ai\ProposeRunner(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Ai\AiCataloguer::class),
                    $container->get(Service\Content\MediaSourceInterface::class),
                    [new Service\Content\ElpxDeclaredAlignment(), 'fromFile'],
                    [new Service\Ai\DeclaredAlignmentResolver(
                        $container->get('Omeka\ApiManager'),
                        $container->get(Service\Curriculum\CurriculumTerms::class)
                    ), 'resolve'],
                    // Decision 2026-12-16: on unless the setting is explicitly '0'.
                    '0' !== (string) $container->get('Omeka\Settings')
                        ->get(Service\Llm\LlmSettings::USE_EXISTING_ANCHOR, '1')
                );
            },
            // Canal de estado/resultado del propose asíncrono (fichero privado, TASK-020).
            Service\Ai\ProposalStore::class => function ($container) {
                return new Service\Ai\ProposalStore(sys_get_temp_dir() . '/oer-manager-proposals');
            },
            // TASK-011: the AI proposal stored in the REA (private curation:data).
            Service\Ai\StoredProposalWriter::class => function ($container) {
                $entityManager = $container->get('Omeka\EntityManager');
                $api = $container->get('Omeka\ApiManager');
                $propertyId = null;
                $resolved = false;
                return new Service\Ai\StoredProposalWriter(
                    function () use ($entityManager, $api, &$propertyId, &$resolved) {
                        if (!$resolved) {
                            $resolved = true;
                            $found = $api->search('properties', ['term' => Service\Ai\StoredProposal::TERM])
                                ->getContent();
                            $propertyId = $found ? (int) $found[0]->id() : null;
                        }
                        return null === $propertyId
                            ? null
                            : $entityManager->getReference(\Omeka\Entity\Property::class, $propertyId);
                    },
                    static fn () => new \Omeka\Entity\Value()
                );
            },
            Service\Ai\StoredProposals::class => function ($container) {
                return new Service\Ai\StoredProposals(
                    $container->get('Omeka\EntityManager'),
                    $container->get(Service\Ai\StoredProposalWriter::class)
                );
            },
            Service\Wizard\ReaWizardSave::class => function ($container) {
                return new Service\Wizard\ReaWizardSave(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\Curation\CurationWriter::class),
                    $container->get(Service\GovernanceService::class),
                    $container->get(Service\RecatalogService::class),
                    $container->get(Service\Workflow\WorkflowService::class),
                    $container->get(Service\Wizard\WizardUploadStore::class),
                    $container->get(Service\ReaTemplateFields::class),
                    $container->get(Service\ReaSite::class),
                    $container->get('Omeka\Settings'),
                    // A media created on its own joins its item's media in memory (indexed by id,
                    // as Item::$media is): Omeka's MediaAdapter only sets the media's item.
                    static function (int $itemId, int $mediaId) use ($container): void {
                        $entityManager = $container->get('Omeka\EntityManager');
                        $item = $entityManager->find(\Omeka\Entity\Item::class, $itemId);
                        $media = $entityManager->find(\Omeka\Entity\Media::class, $mediaId);
                        if (null !== $item && null !== $media) {
                            $item->getMedia()->set($mediaId, $media);
                        }
                    }
                );
            },
            // Media names are looked up id-only (the media API has no `source`
            // filter); DuplicateFinder reads each item through the API, so ACL applies.
            Service\Wizard\DuplicateFinder::class => function ($container) {
                $api = $container->get('Omeka\ApiManager');
                $entityManager = $container->get('Omeka\EntityManager');
                $classes = $api->search('resource_classes', ['term' => 'lrmi:LearningResource'])->getContent();
                return new Service\Wizard\DuplicateFinder(
                    $api,
                    static function (string $name) use ($entityManager): array {
                        $rows = $entityManager->createQuery(
                            'SELECT IDENTITY(m.item) AS item FROM Omeka\Entity\Media m WHERE m.source = :name'
                        )->setParameter('name', $name)->setMaxResults(20)->getScalarResult();
                        return array_values(array_unique(array_map(static fn (array $r) => (int) $r['item'], $rows)));
                    },
                    $classes ? (int) $classes[0]->id() : null
                );
            },
            // TASK-077: the wizard's uploads, private and by token (as ProposalStore).
            Service\Wizard\WizardUploadStore::class => function ($container) {
                return new Service\Wizard\WizardUploadStore(sys_get_temp_dir() . '/oer-manager-wizard');
            },
            Service\Ai\BatchProposeEligibility::class => function ($container) {
                return new Service\Ai\BatchProposeEligibility(
                    $container->get('Omeka\ApiManager'),
                    $container->get(Service\IdConstraintResolver::class)
                );
            },
        ],
    ],
    // TASK-077: the wizard's file, stored in step ①, ingested at `save`.
    'media_ingesters' => [
        'factories' => [
            Media\Ingester\WizardIngester::NAME => function ($container) {
                $auth = $container->get('Omeka\AuthenticationService');
                return new Media\Ingester\WizardIngester(
                    $container->get(Service\Wizard\WizardUploadStore::class),
                    $container->get('Omeka\File\TempFileFactory'),
                    static function () use ($auth): ?int {
                        $identity = $auth->getIdentity();
                        return $identity ? (int) $identity->getId() : null;
                    }
                );
            },
        ],
    ],
    'form_elements' => [
        'invokables' => [
            Form\ConfigForm::class => Form\ConfigForm::class,
        ],
    ],
    'router' => [
        'routes' => [
            // ADR-0051: public and outside the admin; it answers 204 to everybody.
            Controller\Site\UsageController::ROUTE => [
                'type' => \Laminas\Router\Http\Literal::class,
                'options' => [
                    'route' => '/oer-manager-usage',
                    'defaults' => ['controller' => Controller\Site\UsageController::class, 'action' => 'index'],
                ],
            ],
            'admin' => [
                'child_routes' => [
                    'oer-manager' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\IndexController::class,
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                    'oer-manager-stats' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager/stats[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\StatsController::class,
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                    'oer-manager-import' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager/import[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\ImportController::class,
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                    'oer-manager-integrity' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager/integrity[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\IntegrityController::class,
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                    'oer-manager-batch' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager/batch[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\GovernanceBatchController::class,
                                'action' => 'form',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                    'oer-manager-wizard' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager/wizard[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\ReaWizardController::class,
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                    'oer-manager-ai-batch' => [
                        'type' => Segment::class,
                        'options' => [
                            'route' => '/oer-manager/ai-batch[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'OERManager\Controller\Admin',
                                'controller' => Controller\Admin\AiBatchController::class,
                                'action' => 'form',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                ],
            ],
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            [
                'label' => 'OER Manager', // @translate
                'order' => -2,
                'route' => 'admin/oer-manager',
                'resource' => Controller\Admin\IndexController::class,
                // TASK-067: curators only (a proposer would land on a 403).
                'privilege' => 'index',
                'pages' => [
                    // ADR-0023 §3: Module::labelQueue() writes the counts before
                    // rendering. TASK-106: two entries, because only a proposal
                    // has somebody waiting. Oldest catalogue entry first.
                    [
                        'id' => 'oer-queue',
                        'label' => 'Propuestas pendientes', // @translate
                        'route' => 'admin/oer-manager',
                        'query' => ['status' => 'proposed', 'sort_by' => 'created', 'sort_order' => 'asc'],
                        'resource' => Controller\Admin\IndexController::class,
                        'privilege' => 'index',
                    ],
                    [
                        'id' => 'oer-out-of-flow',
                        'label' => 'Públicos sin publicar', // @translate
                        'route' => 'admin/oer-manager',
                        'query' => ['status' => 'out_of_flow', 'sort_by' => 'created', 'sort_order' => 'asc'],
                        'resource' => Controller\Admin\IndexController::class,
                        'privilege' => 'index',
                    ],
                    // TASK-029: la configuración deja el listado de Módulos y
                    // cuelga de aquí. `privilege` hace que la entrada solo se
                    // pinte a quien puede entrar (global_admin desde TASK-067).
                    [
                        'label' => 'Configuración', // @translate
                        'route' => 'admin/oer-manager',
                        'action' => 'config',
                        'resource' => Controller\Admin\IndexController::class,
                        'privilege' => 'config',
                    ],
                    [
                        'label' => 'Estadísticas', // @translate
                        'route' => 'admin/oer-manager-stats',
                        'resource' => Controller\Admin\StatsController::class,
                        'privilege' => 'index',
                    ],
                    // TASK-118: global administrator only, as Configuración.
                    [
                        'label' => 'Importar lote', // @translate
                        'route' => 'admin/oer-manager-import',
                        'resource' => Controller\Admin\ImportController::class,
                        'privilege' => 'index',
                    ],
                    [
                        'label' => 'Integridad', // @translate
                        'route' => 'admin/oer-manager-integrity',
                        'resource' => Controller\Admin\IntegrityController::class,
                        'privilege' => 'index',
                    ],
                ],
            ],
            // «Mis recursos educativos» (TASK-067, TASK-099): the proposer's own entry.
            [
                'label' => 'Mis recursos educativos', // @translate
                // TASK-107: before the entries of other modules, whose order is 0.
                'order' => -1,
                'route' => 'admin/oer-manager',
                'action' => 'my-proposals',
                'resource' => Controller\Admin\IndexController::class,
                'privilege' => 'my-proposals',
            ],
        ],
    ],
    // Strings of `Omeka.jsTranslate()` that go through the translator
    // (NFR-005). TASK-064 slice 4 registers the knowledge/criteria tree's;
    // `// @translate` puts them in the template for the catalogues.
    'js_translate_strings' => [
        'Editar', // @translate
        'Completar', // @translate
        'Ya no cumple el filtro', // @translate
        'Puede no estar al día: recarga la página', // @translate
        'Resolver en el editor', // @translate
        'Revisar en el editor', // @translate
        'Elige primero la asignatura (materia en curso) para ver sus saberes y criterios.', // @translate
        'La asignatura elegida no es una materia en curso del currículo.', // @translate
        'Alguna asignatura elegida no es una materia en curso del currículo y no tiene árbol.', // @translate
        'Sin términos vigentes en esta asignatura.', // @translate
        'No se pudo cargar el árbol del currículo.', // @translate
        'Cargando…', // @translate
        'Desplegar', // @translate
        'seleccionados', // @translate
        'retirado', // @translate
        'fuera del árbol', // @translate
        'Término retirado del currículo. Sustituto:', // @translate
        'Término retirado del currículo sin sustituto.', // @translate
        'No está en el árbol de la asignatura elegida.', // @translate
        // Text filter of each tree (owner decision 2026-11-17).
        'Filtrar:', // @translate
        'Ningún término coincide con el filtro.', // @translate
        '1 coincidencia', // @translate
        'coincidencias', // @translate
        // TASK-065: history timeline and the labels the client now translates.
        'término retirado (#%s)', // @translate
        'Ver 5 más', // @translate
        'Deshecho', // @translate
        'Propuesto para revisión', // @translate
        'Propuesta retirada', // @translate
        'Reabierto', // @translate
        'Despublicado', // @translate
        'Asignar tipo de recurso', // @translate
        'vaciada', // @translate
        'Curso', // @translate
        'Saberes básicos', // @translate
        'Criterios de evaluación', // @translate
        'Materia', // @translate
        'Temática', // @translate
        'Un recurso lleva como máximo tres temáticas. Quita una para añadir otra.', // @translate
        'Sugeridos por la materia:', // @translate
        'Añadir temática', // @translate
        'Añadido:', // @translate
        'Licencia', // @translate
        'Autoría', // @translate
        'Editor', // @translate
        'Titular de derechos', // @translate
        'Fuente', // @translate
        // ADR-0037: the accessibility warning.
        'Aviso de accesibilidad', // @translate
        'Sin aviso de accesibilidad', // @translate
        // TASK-096: the advanced search.
        'Elige un término de la lista o borra el texto.', // @translate
        // TASK-095: the resource type, edited in the drawer.
        'Tipo de recurso', // @translate
        'Sin tipo', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        'Qué falla y dónde. Lo leen los curadores y quien propone el recurso, no el sitio público. No impide publicar.', // @translate
        'El texto no puede pasar de 500 caracteres.', // @translate
        'Un recurso descartado conserva el aviso que tiene.', // @translate
        // TASK-065 part B: the re-cataloguer as a tree.
        'Cursos', // @translate
        'Añadir curso', // @translate
        'Añadir materia de', // @translate
        'Curso añadido:', // @translate
        'Materia añadida:', // @translate
        'Quitar curso', // @translate
        'Quitar materia', // @translate
        'Quitar', // @translate
        'Quitado:', // @translate
        '¿Quitar', // @translate
        'y sus', // @translate
        'términos?', // @translate
        'materia', // @translate
        'materias', // @translate
        'saber', // @translate
        'saberes', // @translate
        'criterio', // @translate
        'criterios', // @translate
        'Sin encajar', // @translate
        'No cuelgan de un curso o una materia elegidos. Quítalos o añade lo que les falta.', // @translate
        'Añadir su curso', // @translate
        'Añade un curso para empezar.', // @translate
        'IA', // @translate
        'Sustituto:', // @translate
        '1 resultado', // @translate
        'resultados', // @translate
        'inválido:', // @translate
        // TASK-065 B8: master-detail editor.
        'Anclaje curricular', // @translate
        'Estructura del anclaje', // @translate
        // TASK-065 B8 addendum: «Explorar cursos», «Ver materias», twisty note.
        'Explorar cursos', // @translate
        'Ver materias', // @translate
        'Ver materias de', // @translate
        'Añadido', // @translate
        'No se pudo cargar la lista.', // @translate
        'sub-saber', // @translate
        'sub-saberes', // @translate
        'sub-criterio', // @translate
        'sub-criterios', // @translate
        'elegido', // @translate
        'Sin resultados', // @translate
        'La selección cambió: revisa los cambios de nuevo.', // @translate
        'Añadir curso…', // @translate
        'propuestas de la IA', // @translate
        'Añadir', // @translate
        'Añade una materia a un curso para elegir sus saberes y criterios.', // @translate
        'Añade un curso y una materia para elegir sus saberes y criterios.', // @translate
        'Términos de la materia', // @translate
        'Filtrar', // @translate
        'Código o texto…', // @translate
        'elegidos', // @translate
        '1 cambio sin confirmar', // @translate
        'cambios sin confirmar', // @translate
        'Sin cambios', // @translate
        'Revisar cambios', // @translate
        'Revisar los cambios', // @translate
        'Nada se escribe en el recurso educativo hasta que confirmes.', // @translate
        'Seguir editando', // @translate
        'Resumen', // @translate
        'Se añaden', // @translate
        'Se quitan', // @translate
        'Propuestos por la IA', // @translate
        'Se guarda quién y cuándo, y podrás deshacerlo desde el historial.', // @translate
        'Confirmar re-catalogación', // @translate
        '¿Deshacer el último cambio de este recurso educativo?', // @translate
        'Se perderá la edición que tienes abierta sin guardar.', // @translate
        'Detener la propuesta', // @translate
        'Proponer con IA', // @translate
        // TASK-035: refusals the re-cataloguer shows from the server's `message`.
        ...array_values(Service\Workflow\RecatalogRule::MESSAGES),
        Controller\Admin\IndexController::NOT_FOUND_MESSAGE,
        Controller\Admin\IndexController::GOVERNANCE_UNDO_MESSAGE,
        // TASK-070: «Siguiente» after a workflow action, and the row's new state.
        'Siguiente', // @translate
        'Recargar la lista', // @translate
        'Publicado', // @translate
        'Rechazado', // @translate
        'Descartado', // @translate
        'Propuesto', // @translate
        // TASK-085: the drawer's seal line, repainted after a governance save.
        'Sin sello REA', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        'Pendiente: se actualizará al guardar el recurso educativo o al recalcular los valores derivados.', // @translate
        Service\Seal\ReaSeal::MISSING_LICENCE,
        Service\Seal\ReaSeal::NOT_OPEN,
        Service\Seal\ReaSeal::MISSING_CREATOR,
        Service\Seal\ReaSeal::MISSING_RIGHTS_HOLDER,
        // TASK-055 (ADR-0029): the review note of a proposal declared in an eXeLearning package.
        'Anclaje curricular tomado del paquete eXeLearning (iDevice LOMLOE); no se ha usado IA para él.', // @translate
        'No se encontraron en el currículo (complétalos a mano):', // @translate
        // TASK-068 option 2: «más sugerencias» above the knowledge and criteria trees.
        'Más sugerencias de la IA', // @translate
        'De más a menos probable. Márcalas para añadirlas.', // @translate
        'Curso', // @translate
        'Materia', // @translate
        'Saberes básicos', // @translate
        'Criterios de evaluación', // @translate
        // TASK-085: the notes of the derived fields on the item form (asset/js/derived-lock.js).
        'Lo calcula el módulo a partir de la licencia, la autoría y el titular de derechos.', // @translate
        'Lo calcula el módulo a partir de la materia (schema:about).', // @translate
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    // Vista maestra (TASK-003/028): tipos propios bajo la clave `oer_items`,
    // que es independiente de la del browse nativo de items.
    'column_types' => [
        'invokables' => [
            'oerAlignmentStatus' => ColumnType\AlignmentStatus::class,
            'oerIsPublic' => ColumnType\IsPublic::class,
            'oerModified' => ColumnType\Modified::class,
            'oerId' => ColumnType\Id::class,
            'oerResourceTemplate' => ColumnType\ResourceTemplate::class,
            'oerCurricular' => ColumnType\Curricular::class,
            // Genérico: ya no se ofrece en el selector, pero sigue registrado
            // porque hay selecciones guardadas que lo usan (TASK-042).
            'oerGovernanceValue' => ColumnType\GovernanceValue::class,
            Service\Governance\GovernanceColumns::LICENCE => ColumnType\Licence::class,
            Service\Governance\GovernanceColumns::RESOURCE_TYPE => ColumnType\ResourceType::class,
        ],
        'factories' => [
            // Value necesita FormElementManager y ApiManager, igual que el del core.
            'oerValue' => function ($container) {
                return new ColumnType\Value(
                    $container->get('FormElementManager'),
                    $container->get('Omeka\ApiManager')
                );
            },
            'oerIntegrity' => function ($container) {
                return new ColumnType\Integrity(
                    $container->get(Service\IntegrityChecker::class)
                );
            },
        ],
    ],
    // Reequilibrio de ADR-0013 (TASK-028 rebanada 2): la tabla pasa de mostrar
    // el anclaje —que está al 100 %— a mostrar la gobernanza, que está vacía.
    // Ocho columnas contando el Título, que lo pinta la plantilla: es el tope
    // que TASK-027 §3 fijó para no forzar scroll horizontal en el admin.
    //
    // Los oerValue de lrmi:educationalLevel y schema:about salen (los fusiona
    // oerCurricular) y el de dcterms:rights también (lo sustituye la celda con
    // estado vacío). Siguen REGISTRADOS: un curador puede reactivarlos desde la
    // configuración nativa de columnas.
    //
    // OJO: column_defaults solo aplica a quien NO haya guardado su propia
    // selección. Quien la guardó tras la rebanada 1 conserva las columnas
    // viejas hasta que la reajuste.
    'column_defaults' => [
        'admin' => [
            'oer_items' => [
                // `oerAlignmentStatus` sale del juego por defecto: su señal la
                // absorbe `oerCurricular`, que ahora rotula «Anclaje curricular»
                // y funde el estado con los pares materia→curso. Sigue
                // REGISTRADA y su `statusFor()` alimenta el filtro de tres
                // estados, que no cambia.
                ['type' => 'oerIntegrity'],
                ['type' => 'oerCurricular'],
                // TASK-042: property y texto de vacío van con el tipo
                // (GovernanceColumns), no aquí, para que la columna sea la
                // misma que un usuario añade desde su selector.
                ['type' => Service\Governance\GovernanceColumns::RESOURCE_TYPE],
                ['type' => Service\Governance\GovernanceColumns::LICENCE],
                // ADR-0041: no `oerIsPublic`; the state's badge says it. Still
                // registered, so a user can add it back.
                ['type' => 'oerModified'],
            ],
        ],
    ],
    'browse_defaults' => [
        'admin' => [
            'oer_items' => ['sort_by' => 'modified', 'sort_order' => 'desc'],
        ],
    ],
    // TASK-070: «Cola (N)» sorts by catalogue entry date, which no column
    // offers; without this the sort selector would show another option.
    'sort_defaults' => [
        'admin' => [
            'oer_items' => [
                'created' => 'Fecha de alta', // @translate
            ],
        ],
    ],
    // Commands for omeka-s-cli (https://github.com/GhentCDH/Omeka-S-Cli), loaded only by omeka-s-cli.
    'omeka_s_cli' => [
        'api' => '^0.2',
        'commands' => [
            Cli\IntegrityCheckCommand::class,
            Cli\ResyncDerivedCommand::class,
            Cli\StatsExportCommand::class,
            Cli\ConfigExportCommand::class,
            Cli\ConfigImportCommand::class,
            Cli\ImportLotCommand::class,
            Cli\MigrateAxesCommand::class,
            Cli\LinkAxesCommand::class,
        ],
    ],
];
