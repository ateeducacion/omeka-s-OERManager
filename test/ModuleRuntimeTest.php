<?php

namespace OERManager\Test;

use OERManager\Module;
use OERManager\Form\ConfigForm;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use OERManager\Service\Workflow\WorkflowService;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Laminas\EventManager\Event;
use OERManager\Service\Workflow\StatusGuard as StatusGuardAlias;
use OERManager\Service\Workflow\WorkflowScope;
use PHPUnit\Framework\TestCase;

class ModuleRuntimeTest extends TestCase
{
    private function module(array $map): Module
    {
        $module = new Module();
        $services = $this->createMock(\Laminas\ServiceManager\ServiceLocatorInterface::class);
        $services->method('get')->willReturnCallback(static fn ($name) => $map[$name]);
        $module->setServiceLocator($services);
        return $module;
    }

    public function testLifecycleAclAndListenerContracts(): void
    {
        // TASK-067: the bootstrap adds the REA roles under IsolatedSites'
        // site_editor and grants the module only to them (matrix: ReaAclTest).
        $acl = \Omeka\Permissions\Acl::core();
        $acl->addRole('site_editor', 'editor');
        $assertion = new \OERManager\Permissions\ReaWriteAssertion(
            new \OERManager\Service\Workflow\ReaStateReader(new \stdClass()),
            new \OERManager\Service\ReaSite(
                $this->createStub(Manager::class),
                $this->createStub(\Omeka\Settings\Settings::class),
                new \stdClass()
            ),
            new WorkflowScope(),
            fn () => new \OERManager\Service\Workflow\Actor(\OERManager\Service\Workflow\Actor::OTHER, null),
            $this->createStub(\OERManager\Service\Curriculum\CurriculumProtection::class)
        );
        $module = $this->module([
            'Omeka\Acl' => $acl,
            \OERManager\Permissions\ReaWriteAssertion::class => $assertion,
        ]);
        $module->init($this->createMock(\Laminas\ModuleManager\ModuleManagerInterface::class));
        $module->onBootstrap(new \Laminas\Mvc\MvcEvent());
        $index = \OERManager\Controller\Admin\IndexController::class;
        $this->assertTrue($acl->inheritsRole('rea_curador', 'site_editor', true));
        $this->assertTrue($acl->isAllowed('rea_curador', $index, 'recatalog-apply'));
        $this->assertTrue($acl->isAllowed('rea_proponente', $index, 'propose'));
        foreach (['editor', 'site_editor', 'site_admin', 'reviewer', 'author'] as $role) {
            $this->assertFalse($acl->isAllowed($role, $index, 'index'), $role);
            $this->assertFalse($acl->isAllowed($role, $index, 'propose'), $role);
        }
        $this->assertFalse($acl->isAllowed('rea_curador', $index, 'config'));
        // ADR-0026 layer 1 is wired at bootstrap, on the two REA roles only.
        $this->assertNotEmpty($acl->rulesNaming('rea_curador'));
        $this->assertSame([], array_filter(
            $acl->rulesNaming('site_editor'),
            fn (array $r) => [] !== array_intersect((array) $r[2], \OERManager\Permissions\ReaAcl::WRITE_RESOURCES)
        ));
        $this->assertTrue($acl->isAllowed('global_admin', $index, 'config'));
        $events = $this->createMock(\Laminas\EventManager\SharedEventManagerInterface::class);
        $events->expects($this->exactly(28))->method("attach");
        $module->attachListeners($events);
        $module->install($module->getServiceLocator());
        $this->assertIsArray($module->getConfig());
    }

    /**
     * ADR-0023 §1.6: on uninstall the users of a REA role go back to its
     * parent, so nobody keeps a role the ACL will no longer know.
     */
    public function testUninstallMovesReaUsersBackToTheParentRole(): void
    {
        foreach ([true => ['site_editor', 'site_editor'], false => ['author', 'editor']] as $isolated => $targets) {
            $acl = \Omeka\Permissions\Acl::core();
            if ($isolated) {
                $acl->addRole('site_editor', 'editor');
            }
            $connection = new class {
                public array $statements = [];
                public function executeStatement($sql, array $params = [])
                {
                    $this->statements[] = [$sql, $params];
                    return 1;
                }
            };
            $settings = new \Omeka\Settings\Settings();
            $settings->set('oermanager_rea_site_id', 1);
            $settings->set('oermanager_curriculum_site_id', $isolated ? 13 : 1);
            $module = $this->module([
                'Omeka\Acl' => $acl,
                'Omeka\Connection' => $connection,
                'Omeka\Settings' => $settings,
            ]);
            $module->uninstall($module->getServiceLocator());
            if ($isolated) {
                // TASK-107: the curriculum is closed first, while the roles are still there; never the REA site.
                [$sql, $params] = array_shift($connection->statements);
                $this->assertStringStartsWith('DELETE FROM site_permission', $sql);
                $this->assertSame([13, 'viewer', 'rea_proponente', 'rea_curador'], $params);
            }
            $this->assertSame([
                ['UPDATE user SET role = ? WHERE role = ?', [$targets[0], 'rea_proponente']],
                ['UPDATE user SET role = ? WHERE role = ?', [$targets[1], 'rea_curador']],
            ], $connection->statements);
        }
    }

    /** TASK-107: a proposer who asks for the master view is sent to their list; whoever may see it is not. */
    public function testAProposerIsSentFromTheMasterViewToTheirList(): void
    {
        foreach (['rea_proponente' => true, 'rea_curador' => false] as $role => $isSent) {
            $response = new class {
                public ?int $status = null;
                public array $headers = [];
                public function getHeaders(): static
                {
                    return $this;
                }
                public function addHeaderLine(string $name, string $value): void
                {
                    $this->headers[$name] = $value;
                }
                public function setStatusCode(int $status): void
                {
                    $this->status = $status;
                }
            };
            $event = new class ($response) extends \Laminas\Mvc\MvcEvent {
                public function __construct(private object $answer)
                {
                }
                public function getRouteMatch()
                {
                    return new class {
                        public function getMatchedRouteName(): string
                        {
                            return 'admin/oer-manager';
                        }
                        public function getParam(string $name): string
                        {
                            return 'index';
                        }
                    };
                }
                public function getResponse()
                {
                    return $this->answer;
                }
            };
            $acl = new class ($role) {
                public function __construct(private string $role)
                {
                }
                public function userIsAllowed(string $resource, string $privilege): bool
                {
                    return 'my-proposals' === $privilege || 'rea_curador' === $this->role;
                }
            };
            $module = $this->module(['Omeka\Acl' => $acl, 'ViewHelperManager' => $this->urls()]);

            $this->assertSame($isSent ? $response : null, $module->sendProposerHome($event));
            $this->assertSame($isSent ? 302 : null, $response->status);
            $this->assertSame($isSent ? ['Location' => '/admin/oer-manager/my-proposals'] : [], $response->headers);
        }
    }

    /** TASK-107: only the dashboard is replaced, and only for proposers. */
    public function testAfterSigningInAProposerGoesToTheirList(): void
    {
        $module = $this->module(['ViewHelperManager' => $this->urls()]);
        $storage = \Laminas\Session\Container::getDefaultManager()->getStorage();
        foreach ([
            ['rea_proponente', '/admin', '/admin/oer-manager/my-proposals'],
            ['rea_proponente', '/admin/item/5', '/admin/item/5'],
            ['rea_curador', '/admin', '/admin'],
        ] as [$role, $target, $expected]) {
            $storage->offsetSet('redirect_url', $target);
            $user = new class ($role) {
                public function __construct(private string $role)
                {
                }
                public function getRole(): string
                {
                    return $this->role;
                }
            };
            $module->chooseLoginTarget((new Event())->setTarget($user));
            $this->assertSame($expected, $storage->offsetGet('redirect_url'), $role . ' ' . $target);
        }
        $storage->offsetSet('redirect_url', '/admin');
        $module->chooseLoginTarget((new Event())->setTarget('not a user'));
        $this->assertSame('/admin', $storage->offsetGet('redirect_url'));
    }

    private function urls(): object
    {
        return new class {
            public function get(string $name): \Closure
            {
                return static fn (string $route, array $params = []): string =>
                    '/' . $route . (isset($params['action']) ? '/' . $params['action'] : '');
            }
        };
    }

    /** TASK-064 (ADR-0022): the upgrade removes the settings of the ADR-0009 graph, and only those. */
    public function testUpgradeDeletesTheLegacyCurriculumSettings(): void
    {
        $settings = new \Omeka\Settings\Settings();
        foreach (\OERManager\Service\ConfigPayload::LEGACY_SETTINGS as $legacy) {
            $settings->set($legacy, 'Curso');
        }
        $settings->set('oermanager_axis_termset_item_id', 9);
        $module = $this->module(['Omeka\Settings' => $settings]);
        $module->upgrade('0.9.0', '1.0.0', $module->getServiceLocator());
        $this->assertSame(['oermanager_axis_termset_item_id' => 9], $settings->values);
        $module->upgrade('1.0.0', '1.0.1', $module->getServiceLocator());
        $this->assertSame(['oermanager_axis_termset_item_id' => 9], $settings->values);
    }

    public function testSearchFilterChipsResolveTitlesAndKeepMissingIds(): void
    {
        $api = $this->createMock(Manager::class);
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('displayTitle')->willReturn('Course');
        $api->method('read')->willReturnCallback(static function ($resource, $id) use ($item) {
            if ($id === 2) {
                throw new \RuntimeException();
            }
            return new Response($item);
        });
        $event = new Event();
        $event->setParam('filters', ['Existing' => ['keep']]);
        $event->setParam('query', ['title' => 'Title', 'visibility' => 'public', 'stage' => 1, 'subject' => 2,
            'missing' => ['licence', 'invalid', []], 'integrity' => 'warning']);
        $this->module(['Omeka\ApiManager' => $api])->addSearchFilters($event);
        $filters = $event->getParam('filters');
        $this->assertSame(['keep'], $filters['Existing']);
        $this->assertSame(['Course'], $filters['Curso']);
        $this->assertSame(['2'], $filters['Materia']);
        $this->assertSame(['Sin licencia'], $filters['Gobernanza']);
        $this->assertSame(['Con incidencias'], $filters['Integridad']);
    }

    /** @param bool $requiredFields whether the REA template has required properties */
    private function chips(array $query, bool $requiredFields = true): array
    {
        $resolver = $this->createMock(\OERManager\Service\IdConstraintResolver::class);
        $resolver->method('hasRequiredFields')->willReturn($requiredFields);
        $translator = new class {
            public function translate($text)
            {
                return $text;
            }
        };
        $event = new Event();
        $event->setParam('filters', []);
        $event->setParam('query', $query);
        $this->module([
            'Omeka\ApiManager' => $this->createMock(Manager::class),
            'MvcTranslator' => $translator,
            \OERManager\Service\IdConstraintResolver::class => $resolver,
            'OERManager\Service\Governance\VocabEntries\Licence' => new \OERManager\Service\Governance\VocabEntries(
                2,
                static fn (int $id): array => [
                    ['uri' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'label' => 'CC BY-SA'],
                ]
            ),
        ])->addSearchFilters($event);
        return $event->getParam('filters');
    }

    /** TASK-096: the licence filter carries a URI; its chip shows the label of the vocabulary. */
    public function testLicenceChipShowsTheLabelOfTheVocabulary(): void
    {
        $uri = 'https://creativecommons.org/licenses/by-sa/4.0/';
        $this->assertSame(['CC BY-SA'], $this->chips(['licence' => $uri])['Licencia']);
        $this->assertSame(['http://other'], $this->chips(['licence' => 'http://other'])['Licencia']);
    }

    /** TASK-070: the queue, required-field and age filters have readable chips. */
    public function testQueueRequiredAndAgeChips(): void
    {
        $filters = $this->chips(['status' => 'queue', 'missing' => ['required'], 'age' => '30']);

        $this->assertSame(['En cola'], $filters['Estado']);
        $this->assertSame(['Sin campo obligatorio'], $filters['Gobernanza']);
        $this->assertSame(['Creado hace más de 30 días'], $filters['Antigüedad']);
    }

    /** TASK-070 review: without a readable REA template the filter does nothing, so it gets no chip. */
    public function testRequiredChipNeedsATemplate(): void
    {
        $filters = $this->chips(['missing' => ['licence', 'required']], false);

        $this->assertSame(['Sin licencia'], $filters['Gobernanza']);
    }

    /** TASK-070 review: the age chip comes from MasterViewQuery::AGE_DAYS; other values filter nothing. */
    public function testAgeChipFollowsAgeDays(): void
    {
        foreach (\OERManager\Service\MasterViewQuery::AGE_DAYS as $days) {
            $this->assertSame(
                [sprintf('Creado hace más de %d días', $days)],
                $this->chips(['age' => (string) $days])['Antigüedad']
            );
        }
        foreach (['45', 'abc', '7x'] as $invalid) {
            $this->assertArrayNotHasKey('Antigüedad', $this->chips(['age' => $invalid]), $invalid);
        }
    }

    /** TASK-011: «Propuesta IA» chip, only for the values the search applies. */
    public function testAiProposalChipShowsOnlyKnownValues(): void
    {
        $this->assertSame(['Lista'], $this->chips(['ai_proposal' => 'ready'])['Propuesta IA']);
        $this->assertSame(['Sin propuesta'], $this->chips(['ai_proposal' => 'none'])['Propuesta IA']);
        $this->assertArrayNotHasKey('Propuesta IA', $this->chips(['ai_proposal' => 'bogus']));
    }

    /** TASK-085: «Sello REA» chip, only for the values the search applies. */
    public function testSealChipShowsOnlyKnownValues(): void
    {
        $this->assertSame(['Con sello'], $this->chips(['seal' => 'yes'])['Sello REA']);
        $this->assertSame(['Sin sello'], $this->chips(['seal' => 'no'])['Sello REA']);
        $this->assertArrayNotHasKey('Sello REA', $this->chips(['seal' => 'bogus']));
    }

    /** TASK-070: an array where a single value is expected (`age[]=7`) makes no chip and no warning. */
    public function testArrayValuedFiltersMakeNoChip(): void
    {
        $event = new Event();
        $event->setParam('filters', []);
        $event->setParam('query', ['age' => ['7'], 'status' => ['queue']]);
        $this->module(['Omeka\ApiManager' => $this->createMock(Manager::class)])->addSearchFilters($event);

        $this->assertSame([], $event->getParam('filters'));
    }

    public function testConfigurationFieldsAreOptionalExceptCsrf(): void
    {
        $form = new ConfigForm();
        $form->init();
        $this->assertArrayHasKey('csrf', $form->getElements());
        $spec = $form->getInputFilterSpecification();
        $this->assertArrayNotHasKey('csrf', $spec);
        $this->assertGreaterThan(10, count($spec));
        foreach ($spec as $field) {
            $this->assertFalse($field['required']);
        }
    }

    public function testBrowseSettingsAreAddedToUserSettingsFieldset(): void
    {
        $fieldset = new class {
            public array $elements = [];
            public function add($element)
            {
                $this->elements[$element['name']] = $element;
            }
        };
        $form = new class ($fieldset) {
            public function __construct(private $fieldset)
            {
            }
            public function getOption($name)
            {
                return 7;
            }
            public function get($name)
            {
                TestCase::assertSame('user-settings', $name);
                return $this->fieldset;
            }
        };
        // Omeka's browse-defaults-form.js parses the element value as JSON on
        // load, so the element needs the current config, as core's own have.
        $browse = new class {
            public array $calls = [];
            public function getBrowseConfig(string $context, string $resourceType, ?int $userId = null): array
            {
                $this->calls[] = [$context, $resourceType, $userId];
                return ['sort_by' => 'modified', 'sort_order' => 'desc'];
            }
        };
        $this->module(['Omeka\Browse' => $browse])->addBrowseConfigElements((new Event())->setTarget($form));
        $this->assertCount(2, $fieldset->elements);
        $this->assertSame(7, $fieldset->elements['columns_admin_oer_items']['options']['columns_user_id']);
        $this->assertSame(
            '{"sort_by":"modified","sort_order":"desc"}',
            $fieldset->elements['browse_defaults_admin_oer_items']['attributes']['value'] ?? null
        );
        $this->assertSame([['admin', 'oer_items', 7]], $browse->calls);
    }

    public function testSaveListenerOnlyLogsLearningResourceIssues(): void
    {
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('resourceClass')->willReturn(new ResourceClassRepresentation());
        $item->method('id')->willReturn(7);
        $checker = $this->createMock(IntegrityChecker::class);
        $checker->method('check')->willReturn(new IntegrityResult([
            ['severity' => 'warning', 'code' => 'missing', 'message' => 'Missing title', 'field' => 'title'],
        ]));
        $logger = $this->createMock(\Laminas\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warn')->with($this->stringContains('item 7'));
        $module = $this->module([IntegrityChecker::class => $checker, 'Omeka\Logger' => $logger]);
        foreach ([null, new ItemRepresentation(), $item] as $content) {
            $module->handleItemPostSave((new Event())->setParam('response', new Response($content)));
        }
    }

    /**
     * The REA state services as the module reads them: the listed ids are
     * governed REA of the REA site (5); any other id is an LR item of another site.
     *
     * @param list<int> $governed
     * @return array<string,object>
     */
    private function reaStateServices(array $governed): array
    {
        $reader = $this->createMock(\OERManager\Service\Workflow\ReaStateReader::class);
        $reader->method('item')->willReturnCallback(
            static fn (int $id) => new \OERManager\Service\Workflow\ReaState(
                $id,
                'lrmi:LearningResource',
                in_array($id, $governed, true) ? [5] : [6],
                null,
                false,
                null
            )
        );
        $reaSite = $this->createMock(\OERManager\Service\ReaSite::class);
        $reaSite->method('governingSiteId')->willReturn(5);
        return [
            \OERManager\Service\Workflow\ReaStateReader::class => $reader,
            \OERManager\Service\ReaSite::class => $reaSite,
        ];
    }

    public function testWorkflowActionsRenderOnlyEditableLearningResources(): void
    {
        $api = $this->createMock(Manager::class);
        $acl = $this->createMock(\Omeka\Permissions\Acl::class);
        $acl->method('userIsAllowed')->willReturn(true);
        $module = $this->module($this->reaStateServices([0]) + [
            'Omeka\Acl' => $acl,
            'Omeka\AuthenticationService' => new class {
                public function getIdentity()
                {
                    return new class {
                        public function getId()
                        {
                            return 3;
                        }
                    };
                }
            },
            WorkflowService::class => new WorkflowService($api, new \OERManager\Service\Curation\CurationWriter($api)),
            'Omeka\Settings' => new \Omeka\Settings\Settings(),
            // TASK-039: a vocabulary for reject, none for discard.
            \OERManager\Service\Workflow\ReasonVocabularies::class => new \OERManager\Service\Workflow\ReasonVocabularies(
                new \OERManager\Service\Governance\VocabEntries(41, static fn (): array => [['value' => 'Otro motivo']]),
                new \OERManager\Service\Governance\VocabEntries(null, static fn (): array => [])
            ),
        ]);
        $view = new \Laminas\View\Renderer\PhpRenderer();
        $event = (new Event())->setTarget($view);
        ob_start();
        $module->addWorkflowActions($event);
        $event->setParam('resource', new ItemRepresentation());
        $module->addWorkflowActions($event);
        $this->assertSame('', ob_get_clean());
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('resourceClass')->willReturn(new ResourceClassRepresentation());
        $item->method('userIsAllowed')->willReturn(true);
        $event->setParam('resource', $item);
        ob_start();
        $module->addWorkflowActions($event);
        $this->assertSame('oer-manager/common/workflow-badge[draft]oer-manager/common/workflow-actions', ob_get_clean());
        $args = end($view->partials)[1];
        $this->assertSame(['Otro motivo'], $args['rejectReasons']);
        $this->assertNull($args['discardReasons']);
        // Redesign of 2026-11-18: the button zone brings its layout and its
        // small script; the draft has its badge too (ADR-0041).
        $this->assertSame(['OERManager/css/oer-workflow-badge.css', 'OERManager/css/oer-workflow-actions.css'], $view->stylesheets);
        $this->assertSame(['OERManager/js/workflow-actions.js'], $view->scripts);
        $this->assertFalse($args['canWithdraw'], 'a private draft has nothing to withdraw');
        $this->assertSame('admin/oer-manager/withdraw-proposal', $args['withdrawUrl']);

        // «Retirar propuesta»: only the owner of a Propuesto REA, not another user with the same role.
        foreach ([3 => true, 4 => false] as $ownerId => $expected) {
            $value = $this->createMock(\Omeka\Api\Representation\ValueRepresentation::class);
            $value->method('value')->willReturn('Propuesto');
            $owner = new class ($ownerId) {
                public function __construct(private int $id)
                {
                }
                public function id()
                {
                    return $this->id;
                }
            };
            $proposed = $this->createMock(ItemRepresentation::class);
            $proposed->method('resourceClass')->willReturn(new ResourceClassRepresentation());
            $proposed->method('userIsAllowed')->willReturn(true);
            $proposed->method('value')->willReturn($value);
            $proposed->method('owner')->willReturn($owner);
            $event->setParam('resource', $proposed);
            ob_start();
            $module->addWorkflowActions($event);
            ob_end_clean();
            $this->assertSame($expected, end($view->partials)[1]['canWithdraw'], "owner $ownerId");
        }
    }

    /** Spec G4 (R10): an LR item that is not a governed REA (another site) gets no buttons and no badge. */
    public function testWorkflowActionsAreNotRenderedForALearningResourceThatIsNotGoverned(): void
    {
        $acl = $this->createMock(\Omeka\Permissions\Acl::class);
        $acl->method('userIsAllowed')->willReturn(true);
        $api = $this->createMock(Manager::class);
        $module = $this->module($this->reaStateServices([7]) + [
            'Omeka\Acl' => $acl,
            WorkflowService::class => new WorkflowService($api, new \OERManager\Service\Curation\CurationWriter($api)),
        ]);
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('id')->willReturn(8);
        $item->method('resourceClass')->willReturn(new ResourceClassRepresentation());
        $item->method('userIsAllowed')->willReturn(true);
        $view = new \Laminas\View\Renderer\PhpRenderer();
        ob_start();
        $module->addWorkflowActions((new Event())->setTarget($view)->setParam('resource', $item));
        $this->assertSame('', ob_get_clean());
        $this->assertSame([], $view->partials);
    }

    /**
     * RF-017: el autor de un REA ya propuesto no tiene ninguna acción, pero
     * tiene que ver la insignia; y el rechazado lleva la suya.
     */
    public function testWorkflowBadgeRendersEvenWithoutActions(): void
    {
        $acl = $this->createMock(\Omeka\Permissions\Acl::class);
        $acl->method('userIsAllowed')->willReturn(false);
        $module = $this->module($this->reaStateServices([0]) + [
            'Omeka\Acl' => $acl,
            WorkflowService::class => new WorkflowService($api = $this->createMock(Manager::class), new \OERManager\Service\Curation\CurationWriter($api)),
        ]);
        foreach (['Propuesto' => 'proposed', ' Rechazado ' => 'rejected'] as $raw => $badge) {
            $value = $this->createMock(\Omeka\Api\Representation\ValueRepresentation::class);
            $value->method('value')->willReturn($raw);
            $item = $this->createMock(ItemRepresentation::class);
            $item->method('resourceClass')->willReturn(new ResourceClassRepresentation());
            $item->method('userIsAllowed')->willReturn(false);
            $item->method('value')->willReturnCallback(static fn ($term) => 'curation:status' === $term ? $value : null);
            $view = new \Laminas\View\Renderer\PhpRenderer();
            ob_start();
            $module->addWorkflowActions((new Event())->setTarget($view)->setParam('resource', $item));
            $this->assertSame('oer-manager/common/workflow-badge[' . $badge . ']', ob_get_clean());
            $this->assertSame(['OERManager/css/oer-workflow-badge.css'], $view->stylesheets);
        }
    }

    /** ADR-0041: the item page shows the same seal as the lists. */
    public function testTheItemPageShowsTheStoredSeal(): void
    {
        $acl = $this->createMock(\Omeka\Permissions\Acl::class);
        $acl->method('userIsAllowed')->willReturn(false);
        $module = $this->module($this->reaStateServices([0]) + [
            'Omeka\Acl' => $acl,
            WorkflowService::class => new WorkflowService($api = $this->createMock(Manager::class), new \OERManager\Service\Curation\CurationWriter($api)),
        ]);
        $seal = $this->createMock(\Omeka\Api\Representation\ValueRepresentation::class);
        $seal->method('type')->willReturn('literal');
        $seal->method('isPublic')->willReturn(true);
        $seal->method('value')->willReturn(\OERManager\Service\Seal\ReaSeal::LABEL);
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('resourceClass')->willReturn(new ResourceClassRepresentation());
        $item->method('values')->willReturn([\OERManager\Service\Seal\ReaSeal::TERM => ['values' => [$seal]]]);
        ob_start();
        $module->addWorkflowActions((new Event())->setTarget(new \Laminas\View\Renderer\PhpRenderer())->setParam('resource', $item));
        $this->assertSame('oer-manager/common/workflow-badge[draft]oer-manager/common/rea-seal-icon', ob_get_clean());
    }

    /** A property or class entity with its term. */
    private function member(string $term): object
    {
        return new class ($term) {
            public function __construct(private string $t)
            {
            }
            public function getVocabulary()
            {
                return new class (explode(':', $this->t)[0]) {
                    public function __construct(private string $p)
                    {
                    }
                    public function getPrefix()
                    {
                        return $this->p;
                    }
                };
            }
            public function getLocalName()
            {
                return explode(':', $this->t)[1];
            }
        };
    }

    /** A hydrated Value entity: [term, text, public?, annotation values]. */
    private function valueEntity(string $term, string $text, bool $public = false, array $annotation = []): object
    {
        $annotationEntity = [] === $annotation ? null : new class ($annotation) {
            public function __construct(private array $values)
            {
            }
            public function getValues()
            {
                return $this->values;
            }
        };
        return new class ($this->member($term), $text, $public, $annotationEntity) {
            public function __construct(private $p, private string $v, private bool $pub, private $ann)
            {
            }
            public function getProperty()
            {
                return $this->p;
            }
            public function getType()
            {
                return 'literal';
            }
            public function getValue()
            {
                return $this->v;
            }
            public function getUri()
            {
                return null;
            }
            public function getLang()
            {
                return null;
            }
            public function getValueResource()
            {
                return null;
            }
            public function isPublic()
            {
                return $this->pub;
            }
            public function getValueAnnotation()
            {
                return $this->ann;
            }
        };
    }

    private function entity(?int $id, ?string $class, array $values, array $siteIds = []): object
    {
        return new class ($id, null === $class ? null : $this->member($class), $values, $siteIds) {
            public function __construct(private ?int $id, private $class, private array $values, private array $siteIds)
            {
            }
            public function getSites(): array
            {
                return array_map(static fn (int $id): object => new class ($id) {
                    public function __construct(private int $id)
                    {
                    }
                    public function getId(): int
                    {
                        return $this->id;
                    }
                }, $this->siteIds);
            }
            public function getId()
            {
                return $this->id;
            }
            public function getResourceClass()
            {
                return $this->class;
            }
            public function getValues()
            {
                return $this->values;
            }
        };
    }

    /** A database row of the guard's first query. */
    private static function row(string $class, ?string $term, ?string $text, bool $public = false, ?int $ann = null): array
    {
        return ['class' => $class, 'term' => $term, 'type' => null === $term ? null : 'literal', 'value' => $text,
            'uri' => null, 'lang' => null, 'value_resource_id' => null, 'is_public' => $public ? '1' : '0',
            'value_annotation_id' => $ann];
    }

    /**
     * Security reviews of TASK-067: a hand-made change of curation:status or
     * curation:note on a REA — text, visibility, annotation, class smuggling —
     * is a validation error, unless WorkflowService writes it or the user is
     * global_admin. The database rows are the «before».
     */
    public function testStatusGuardListenerRejectsHandMadeWorkflowValues(): void
    {
        $run = function (object $entity, array $dbRows, ?string $role, ?WorkflowScope $scope = null, array $annRows = []): array {
            $connection = new class ($dbRows, $annRows) {
                public array $calls = [];
                public function __construct(private array $rows, private array $annRows)
                {
                }
                public function fetchAllAssociative($sql, array $params = [])
                {
                    $this->calls[] = $params;
                    return 1 === count($this->calls) ? $this->rows : $this->annRows;
                }
            };
            $identity = null === $role ? null : new class ($role) {
                public function __construct(private string $role)
                {
                }
                public function getRole()
                {
                    return $this->role;
                }
            };
            $auth = new class ($identity) {
                public function __construct(private $identity)
                {
                }
                public function getIdentity()
                {
                    return $this->identity;
                }
            };
            $errors = new class {
                public array $errors = [];
                public function addError($key, $message)
                {
                    $this->errors[$key][] = $message;
                }
            };
            $module = $this->module([
                'Omeka\Connection' => $connection,
                'Omeka\AuthenticationService' => $auth,
                StatusGuardAlias::class => new StatusGuardAlias(),
                WorkflowScope::class => $scope ?? new WorkflowScope(),
            ] + $this->reaStateServices([5]));
            $module->guardWorkflowValues(
                (new Event())->setParam('entity', $entity)->setParam('errorStore', $errors)
            );
            return $errors->errors;
        };
        $lr = 'lrmi:LearningResource';
        $status = fn (string $text, bool $public = false, array $ann = []) => $this->valueEntity('curation:status', $text, $public, $ann);
        $proposed = [self::row($lr, 'curation:status', 'Propuesto')];

        // A proposer writes «Publicado» by hand: rejected.
        $this->assertArrayHasKey('curation:status', $run($this->entity(5, $lr, [$status('Publicado')]), $proposed, 'rea_proponente'));
        // The native form resubmits what it shows: unchanged passes.
        $this->assertSame([], $run($this->entity(5, $lr, [$status('Propuesto')]), $proposed, 'rea_proponente'));
        // Making the status public again is a change.
        $this->assertNotSame([], $run($this->entity(5, $lr, [$status('Propuesto', true)]), $proposed, 'rea_proponente'));
        // Forging who published: the annotation is compared too.
        $stamped = [self::row($lr, 'curation:status', 'Publicado', false, 40)];
        $annRows = [['resource_id' => 40, 'term' => 'dcterms:contributor', 'type' => 'literal', 'value' => 'Cu',
            'uri' => null, 'lang' => null, 'value_resource_id' => null, 'is_public' => '0']];
        $same = [$status('Publicado', false, [$this->valueEntity('dcterms:contributor', 'Cu')])];
        $forged = [$status('Publicado', false, [$this->valueEntity('dcterms:contributor', 'Otro')])];
        $this->assertSame([], $run($this->entity(5, $lr, $same), $stamped, 'rea_proponente', null, $annRows));
        $this->assertNotSame([], $run($this->entity(5, $lr, $forged), $stamped, 'rea_proponente', null, $annRows));
        // global_admin (initial import) passes.
        $this->assertSame([], $run($this->entity(5, $lr, [$status('Publicado')]), $proposed, 'global_admin'));
        // A REA created with a status by hand, or an item turned into a REA with one: rejected.
        $this->assertNotSame([], $run($this->entity(null, $lr, [$status('Publicado')]), [], 'rea_curador'));
        $this->assertNotSame([], $run(
            $this->entity(6, $lr, [$status('Publicado')]),
            [self::row('dctype:Text', 'curation:status', 'Publicado')],
            'rea_curador'
        ));
        // A note by hand on a REA leaving the class is still a change to a REA.
        $this->assertNotSame([], $run(
            $this->entity(5, 'dctype:Text', [$status('Propuesto'), $this->valueEntity('curation:note', 'x')]),
            $proposed,
            'rea_curador'
        ));
        // Items that are not and were not REA are not guarded.
        $this->assertSame([], $run(
            $this->entity(7, 'dctype:Text', [$status('Draft')]),
            [self::row('dctype:Text', null, null)],
            'editor'
        ));
        // WorkflowService's own write passes.
        $scope = new WorkflowScope();
        $errors = $scope->run(5, fn () => $run($this->entity(5, $lr, [$status('Publicado')]), $proposed, 'rea_curador', $scope));
        $this->assertSame([], $errors);
        // The scope of another item gives no bypass.
        $other = new WorkflowScope();
        $errors = $other->run(6, fn () => $run($this->entity(5, $lr, [$status('Publicado')]), $proposed, 'rea_curador', $other));
        $this->assertNotSame([], $errors);

        // ADR-0044: an event of the workflow, forged or erased in the native form; free provenance passes.
        $provenance = 'dcterms:provenance';
        $marker = \OERManager\Service\Workflow\WorkflowEvent::MARKER;
        $record = $this->valueEntity($provenance, 'Rechazado', false, [$this->valueEntity($provenance, $marker)]);
        $stored = [self::row($lr, $provenance, 'Rechazado', false, 41)];
        $storedAnn = [['resource_id' => 41, 'term' => $provenance, 'type' => 'literal', 'value' => $marker,
            'uri' => null, 'lang' => null, 'value_resource_id' => null, 'is_public' => '0']];
        $free = $this->valueEntity($provenance, 'Donado por el centro');
        $this->assertSame([], $run($this->entity(5, $lr, [$free, $record]), $stored, 'rea_proponente', null, $storedAnn));
        $this->assertArrayHasKey($provenance, $run($this->entity(5, $lr, [$free]), $stored, 'rea_proponente', null, $storedAnn));
        $this->assertArrayHasKey($provenance, $run($this->entity(5, 'dctype:Text', []), $stored, 'editor', null, $storedAnn));
        $this->assertArrayHasKey($provenance, $run($this->entity(null, $lr, [$record]), [], 'rea_proponente'));
        // Taking the class off, erasing the record and putting the class back: each save is checked on its own.
        $plain = [self::row('dctype:Text', $provenance, 'Rechazado', false, 41)];
        $this->assertSame([], $run($this->entity(5, 'dctype:Text', [$record]), $stored, 'editor', null, $storedAnn));
        $this->assertArrayHasKey($provenance, $run($this->entity(5, 'dctype:Text', []), $plain, 'editor', null, $storedAnn));
        $this->assertSame([], $run($this->entity(5, $lr, [$record]), $plain, 'editor', null, $storedAnn));

        // ADR-0037: the accessibility warning of a governed REA, removed in the native form.
        $summary = 'schema:accessibilitySummary';
        $warned = [self::row($lr, $summary, 'Sin subtítulos')];
        $kept = $this->entity(5, $lr, [$this->valueEntity($summary, 'Sin subtítulos')]);
        $this->assertSame([], $run($kept, $warned, 'rea_proponente'));
        $this->assertArrayHasKey($summary, $run($this->entity(5, $lr, []), $warned, 'rea_proponente'));
        // Leaving the class in the same save is no way round it.
        $this->assertArrayHasKey($summary, $run($this->entity(5, 'dctype:Text', []), $warned, 'rea_proponente'));
        // schema.org's property stays free on items this module does not govern.
        $this->assertSame([], $run($this->entity(7, $lr, []), $warned, 'editor'));
        $this->assertSame([], $run($this->entity(null, $lr, [$this->valueEntity($summary, 'x')]), [], 'editor'));

        // An item that becomes a REA with this write brings a warning no curator wrote: new, or with its class changed.
        $brought = [$this->valueEntity($summary, 'x', true)];
        foreach (['rea_proponente', 'rea_curador'] as $role) {
            $this->assertArrayHasKey($summary, $run($this->entity(null, $lr, $brought, [5]), [], $role));
        }
        $this->assertSame([], $run($this->entity(null, $lr, $brought, [5]), [], 'global_admin'));
        $this->assertSame([], $run($this->entity(null, 'dctype:Text', $brought, [5]), [], 'rea_proponente'));
        $plain = [self::row('dctype:Text', $summary, 'x', true)];
        $this->assertArrayHasKey($summary, $run($this->entity(7, $lr, $brought, [5]), $plain, 'rea_proponente'));
        // Another site's item with its own warning, put on the REA site.
        $this->assertArrayHasKey($summary, $run($this->entity(7, $lr, $brought, [6, 5]), $warned, 'rea_curador'));
        $this->assertSame([], $run($this->entity(7, $lr, [], [6, 5]), $warned, 'rea_curador'));
    }

    /** ADR-0037 §6: whoever opens the item page reads the warning next to the state, buttons or not. */
    public function testTheItemPageShowsTheAccessibilityWarning(): void
    {
        $api = $this->createMock(Manager::class);
        $acl = $this->createMock(\Omeka\Permissions\Acl::class);
        $acl->method('userIsAllowed')->willReturn(false);
        $module = $this->module($this->reaStateServices([0]) + [
            'Omeka\Acl' => $acl,
            WorkflowService::class => new WorkflowService($api, new \OERManager\Service\Curation\CurationWriter($api)),
        ]);
        $value = $this->createMock(\Omeka\Api\Representation\ValueRepresentation::class);
        $value->method('value')->willReturn('Sin subtítulos');
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('resourceClass')->willReturn(new ResourceClassRepresentation());
        $item->method('value')->willReturnCallback(
            static fn ($term) => 'schema:accessibilitySummary' === $term ? $value : null
        );
        $view = new \Laminas\View\Renderer\PhpRenderer();
        ob_start();
        $module->addWorkflowActions((new Event())->setTarget($view)->setParam('resource', $item));
        $this->assertSame('oer-manager/common/workflow-badge[draft]oer-manager/common/accessibility-warning', ob_get_clean());
        $this->assertSame(['text' => 'Sin subtítulos'], end($view->partials)[1]);
    }

    /** TASK-076: the hydrated entity goes to the writer; a non-entity is ignored. */
    public function testDeriveSubjectListenerHandsTheHydratedEntityToTheWriter(): void
    {
        $writer = new \OERManager\Service\Curriculum\DerivedSubjectWriter(
            static fn (): ?object => null,
            static fn (): object => new \stdClass()
        );
        $module = $this->module([\OERManager\Service\Curriculum\DerivedSubjectWriter::class => $writer]);
        $entity = $this->entity(5, 'lrmi:LearningResource', [$this->valueEntity('dcterms:title', 'REA')]);
        // No schema:about and no stored value: nothing to change, and no error.
        $module->deriveSubject((new Event())->setParam('entity', $entity));
        $module->deriveSubject((new Event())->setParam('entity', 'not an entity'));
        $this->assertCount(1, $entity->getValues());
    }

    /** TASK-085: the hydrated entity goes to the seal writer; a non-entity is ignored. */
    public function testDeriveSealListenerHandsTheHydratedEntityToTheWriter(): void
    {
        $seen = [];
        $writer = $this->createMock(\OERManager\Service\Seal\ReaSealWriter::class);
        $writer->method('apply')->willReturnCallback(static function (object $entity) use (&$seen): bool {
            $seen[] = $entity;
            return false;
        });
        $module = $this->module([\OERManager\Service\Seal\ReaSealWriter::class => $writer]);
        $entity = $this->entity(5, 'lrmi:LearningResource', [$this->valueEntity('dcterms:title', 'REA')]);
        $module->deriveSeal((new Event())->setParam('entity', $entity));
        $module->deriveSeal((new Event())->setParam('entity', 'not an entity'));
        $this->assertSame([$entity], $seen);
    }

    /**
     * «Cola (N)» (ADR-0023 §3): set on admin, non-AJAX pages for users who
     * hold the master view; nobody else pays the count.
     */
    public function testQueueCounterLabelsTheNavigationForCuratorsOnly(): void
    {
        $page = new class {
            public ?string $label = null;
            public function setLabel($label)
            {
                $this->label = null === $this->label ? $label : $this->label . ' | ' . $label;
            }
        };
        $nav = new class ($page) {
            public array $asked = [];
            public function __construct(private $page)
            {
            }
            public function findOneBy($property, $value)
            {
                $this->asked[] = [$property, $value];
                return $this->page;
            }
        };
        $counter = $this->createMock(\OERManager\Service\Workflow\QueueCounter::class);
        $counter->method('counts')->willReturn(['proposed' => 7, 'out_of_flow' => 4]);
        $translator = new class {
            public function translate($text)
            {
                return $text;
            }
        };
        $event = static fn (bool $admin, bool $ajax) => new class ($admin, $ajax) extends \Laminas\Mvc\MvcEvent {
            public function __construct(private bool $admin, private bool $ajax)
            {
            }
            public function getRouteMatch()
            {
                $admin = $this->admin;
                return new class ($admin) {
                    public function __construct(private bool $admin)
                    {
                    }
                    public function getParam($name)
                    {
                        return '__ADMIN__' === $name ? $this->admin : null;
                    }
                };
            }
            public function getRequest()
            {
                $ajax = $this->ajax;
                return new class ($ajax) {
                    public function __construct(private bool $ajax)
                    {
                    }
                    public function isXmlHttpRequest()
                    {
                        return $this->ajax;
                    }
                };
            }
        };
        foreach ([[true, false, 'rea_curador', 'Propuestas pendientes (7) | Públicos sin publicar (4)'], [false, false, 'rea_curador', null],
            [true, true, 'rea_curador', null], [true, false, 'rea_proponente', null]] as [$admin, $ajax, $role, $label]) {
            $page->label = null;
            $acl = \Omeka\Permissions\Acl::core();
            $acl->addRole('site_editor', 'editor');
            \OERManager\Permissions\ReaAcl::register($acl);
            $acl->identityRole = $role;
            $module = $this->module([
                'Omeka\Acl' => $acl,
                'Laminas\Navigation\AdminModule' => $nav,
                \OERManager\Service\Workflow\QueueCounter::class => $counter,
                'MvcTranslator' => $translator,
            ]);
            $module->labelQueue($event($admin, $ajax));
            $this->assertSame($label, $page->label, $role . ($admin ? ' admin' : '') . ($ajax ? ' ajax' : ''));
        }
        $this->assertSame(['id', 'oer-queue'], $nav->asked[0]);
    }

    /**
     * Services the three governed-REA listeners read. $governed lists the item
     * ids the reader reports as governed REA (the REA site id is 5).
     *
     * @param list<int> $governed
     */
    private function governedModule(?string $role, array $governed, array $extra = []): Module
    {
        $reader = $this->createMock(\OERManager\Service\Workflow\ReaStateReader::class);
        $reader->method('item')->willReturnCallback(
            static fn (int $id) => new \OERManager\Service\Workflow\ReaState(
                $id,
                in_array($id, $governed, true) ? 'lrmi:LearningResource' : 'schema:Book',
                in_array($id, $governed, true) ? [5] : [],
                null,
                false,
                null
            )
        );
        $reaSite = $this->createMock(\OERManager\Service\ReaSite::class);
        $reaSite->method('governingSiteId')->willReturn(5);
        $settings = $this->createMock(\Omeka\Settings\Settings::class);
        $settings->method('get')->willReturnCallback(
            static fn ($name) => 'oermanager_rea_template_id' === $name ? '9' : null
        );
        $query = new class {
            public array $params = [];
            public function get($name = null)
            {
                return $this->params[$name] ?? null;
            }
        };
        $request = new class ($query) {
            public function __construct(private $query)
            {
            }
            public function getQuery($name = null)
            {
                return $name === null ? $this->query : $this->query->get($name);
            }
        };
        $role ??= '';
        return $this->module($extra + [
            \OERManager\Service\Workflow\ReaStateReader::class => $reader,
            \OERManager\Service\ReaSite::class => $reaSite,
            'Omeka\Settings' => $settings,
            'Request' => $request,
            'Omeka\AuthenticationService' => new class ($role) {
                public function __construct(private string $role)
                {
                }
                public function getIdentity()
                {
                    return '' === $this->role ? null : new class ($this->role) {
                        public function __construct(private string $role)
                        {
                        }
                        public function getRole()
                        {
                            return $this->role;
                        }
                        public function getId()
                        {
                            return 3;
                        }
                    };
                }
            },
        ]);
    }

    private function itemRep(int $id): ItemRepresentation
    {
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('id')->willReturn($id);
        return $item;
    }

    public function testGovernedNoticeIsForRolesWithoutAWorkflowPlace(): void
    {
        $expected = '<p class="oer-governed-note">'
            . htmlspecialchars(\OERManager\Service\Workflow\ReaWritePolicy::message('role'), ENT_QUOTES, 'UTF-8') . '</p>';
        foreach (['editor' => true, 'rea_curador' => false, 'rea_proponente' => false] as $role => $shown) {
            $module = $this->governedModule($role, [7]);
            $event = (new Event())->setTarget(new \Laminas\View\Renderer\PhpRenderer())->setParam('resource', $this->itemRep(7));
            ob_start();
            $module->addGovernedNotice($event);
            $this->assertSame($shown ? $expected : '', ob_get_clean(), $role);
        }
        // Not a governed REA: nothing.
        $event = (new Event())->setTarget(new \Laminas\View\Renderer\PhpRenderer())->setParam('resource', $this->itemRep(8));
        ob_start();
        $this->governedModule('editor', [7])->addGovernedNotice($event);
        $this->assertSame('', ob_get_clean());
    }

    public function testLockScriptIsAppendedOnEditOfAGovernedReaForEveryoneButAdmin(): void
    {
        foreach (['rea_proponente' => true, 'editor' => true, 'rea_curador' => true, 'global_admin' => false] as $role => $locked) {
            $view = new \Laminas\View\Renderer\PhpRenderer();
            $view->vars['item'] = $this->itemRep(7);
            ob_start();
            $this->governedModule($role, [7])->lockGovernedVisibility((new Event())->setTarget($view));
            $out = ob_get_clean();
            $this->assertSame($locked ? ['OERManager/js/governed-lock.js'] : [], $view->scripts, $role);
            $this->assertSame($locked ? ['module'] : [], $view->scriptTypes, $role);
            $this->assertSame('', $out, 'edit forms print nothing');
        }
        // An ungoverned item is not locked.
        $view = new \Laminas\View\Renderer\PhpRenderer();
        $view->vars['item'] = $this->itemRep(8);
        $this->governedModule('rea_proponente', [7])->lockGovernedVisibility((new Event())->setTarget($view));
        $this->assertSame([], $view->scripts);
    }

    public function testDerivedLockScriptIsAppendedForEveryone(): void
    {
        foreach (['rea_proponente', 'rea_curador', 'editor', 'global_admin'] as $role) {
            $view = new \Laminas\View\Renderer\PhpRenderer();
            ob_start();
            $this->governedModule($role, [])->lockDerivedFields((new Event())->setTarget($view));
            $this->assertSame('', ob_get_clean(), $role);
            $this->assertSame(['OERManager/js/derived-lock.js'], $view->scripts, $role);
            $this->assertSame(['module'], $view->scriptTypes, $role);
        }
    }

    public function testLockScriptIsAppendedOnMediaEditOfAGovernedReaItem(): void
    {
        $media = new class ($this->itemRep(7)) {
            public function __construct(private $item)
            {
            }
            public function item()
            {
                return $this->item;
            }
        };
        $view = new \Laminas\View\Renderer\PhpRenderer();
        $view->vars['media'] = $media;
        $this->governedModule('rea_proponente', [7])->lockGovernedVisibility((new Event())->setTarget($view));
        $this->assertSame(['OERManager/js/governed-lock.js'], $view->scripts);
    }

    public function testAddFormLocksAndExplainsForReaTemplateOnly(): void
    {
        $note = 'Los recursos educativos se crean privados; se publican al curarlos.';
        // The REA template in the query: non-admin actors get the lock and the notice.
        foreach (['rea_proponente' => true, 'editor' => true, 'global_admin' => false] as $role => $locked) {
            $module = $this->governedModule($role, []);
            $module->getServiceLocator()->get('Request')->getQuery()->params['resource_template_id'] = '9';
            $view = new \Laminas\View\Renderer\PhpRenderer();
            ob_start();
            $module->lockGovernedVisibility((new Event())->setTarget($view));
            $out = ob_get_clean();
            $this->assertSame($locked ? ['OERManager/js/governed-lock.js'] : [], $view->scripts, $role);
            $this->assertSame($locked ? '<p class="oer-governed-note">' . $note . '</p>' : '', $out, $role);
        }
        // Nothing identifies a REA form: the server still normalises, the form stays untouched.
        $view = new \Laminas\View\Renderer\PhpRenderer();
        ob_start();
        $this->governedModule('rea_proponente', [])->lockGovernedVisibility((new Event())->setTarget($view));
        $this->assertSame('', ob_get_clean());
        $this->assertSame([], $view->scripts);
    }

    public function testBatchNoticeAppearsWhenASelectedItemIsGoverned(): void
    {
        $note = 'Los recursos educativos de la selección siguen el flujo de curación: se omitirán y quedarán en el registro del trabajo.';
        $cases = [
            'one governed' => [[$this->itemRep(1), $this->itemRep(7)], true],
            'none governed' => [[$this->itemRep(1), $this->itemRep(2)], false],
        ];
        foreach ($cases as $label => [$resources, $shown]) {
            $view = new \Laminas\View\Renderer\PhpRenderer();
            $view->vars['resources'] = $resources;
            $view->vars['query'] = [];
            ob_start();
            $this->governedModule('editor', [7])->addBatchNotice((new Event())->setTarget($view));
            $this->assertSame($shown ? '<p class="oer-governed-note">' . $note . '</p>' : '', ob_get_clean(), $label);
        }
    }

    /** R10: no notice for global_admin; curators are told only visibility and owner changes are dropped. */
    public function testBatchNoticeIsWordedPerRole(): void
    {
        $curator = 'Los cambios de visibilidad o propietario de los recursos educativos de la selección se omitirán.';
        $other = 'Los recursos educativos de la selección siguen el flujo de curación: se omitirán y quedarán en el registro del trabajo.';
        foreach (['global_admin' => '', 'rea_curador' => $curator, 'rea_proponente' => $other, 'editor' => $other] as $role => $note) {
            $view = new \Laminas\View\Renderer\PhpRenderer();
            $view->vars['resources'] = [$this->itemRep(7)];
            $view->vars['query'] = [];
            ob_start();
            $this->governedModule($role, [7])->addBatchNotice((new Event())->setTarget($view));
            $this->assertSame('' === $note ? '' : '<p class="oer-governed-note">' . $note . '</p>', ob_get_clean(), $role);
        }
    }

    public function testBatchNoticeOnAllShowsUnlessTheQueryExcludesReaClass(): void
    {
        $note = 'Los recursos educativos de la selección siguen el flujo de curación: se omitirán y quedarán en el registro del trabajo.';
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturn(new Response([$this->itemRep(42)]));
        foreach ([[[], true], [['resource_class_id' => ['42']], true], [['resource_class_id' => ['5']], false]] as [$query, $shown]) {
            $view = new \Laminas\View\Renderer\PhpRenderer();
            $view->vars['resources'] = [];
            $view->vars['query'] = $query;
            ob_start();
            $this->governedModule('editor', [], ['Omeka\ApiManager' => $api])->addBatchNotice((new Event())->setTarget($view));
            $this->assertSame($shown ? '<p class="oer-governed-note">' . $note . '</p>' : '', ob_get_clean(), json_encode($query));
        }
    }
}
