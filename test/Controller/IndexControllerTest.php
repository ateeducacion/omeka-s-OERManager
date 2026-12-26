<?php

namespace OERManager\Test\Controller;

use OERManager\Controller\Admin\IndexController;
use OERManager\Service\Ai\ProposalStore;
use OERManager\Service\Curation\CurationWriter;
use OERManager\Service\Curation\UndoRouter;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\Governance\VocabEntries;
use OERManager\Service\IntegrityResult;
use OERManager\Service\Llm\LlmSettings;
use OERManager\Service\Workflow\ReasonVocabularies;
use OERManager\Service\Workflow\RecatalogRule;
use OERManager\Service\Workflow\WorkflowService;
use OERManager\Service\Workflow\WorkflowStatus;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Permissions\Exception\PermissionDeniedException;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

class IndexControllerTest extends TestCase
{
    private const CURRICULUM_EVENT = [
        'when' => 'today', 'contributor' => 'Curator', 'summary' => 'Changed',
        'payload' => ['v' => 1, 'op' => 'recatalog', 'undoOf' => null, 'terms' => ['lrmi:teaches' => []]],
    ];

    private IndexController $controller;
    private array $dependencies;
    private ?array $jobInfo = ['class' => \OERManager\Job\AiProposeJob::class, 'ownerId' => 3, 'status' => 'completed'];
    private $params;
    private $request;
    private $api;
    private $item;
    private $messages;
    private string $dir;
    private string $workflowStatus = '';
    private bool $denyWrite = false;
    private bool $missingItem = false;
    private array $issues = [];
    private int $updates = 0;
    private bool $validationRefusal = false;
    /** @var list<string> template fields Omeka misses in every write (TASK-102) */
    private array $missingFields = [];
    private bool $canUpdate = true;
    private bool $isPublic = false;
    /** @var list<array<string,string>> */
    private array $rejectTerms = [];
    /** @var list<string> the resource type vocabulary */
    private array $typeValues = [];
    /** @var list<array<string,string>> */
    private array $discardTerms = [];
    /** @var list<array<string,string>> */
    private array $licenceEntries = [];
    /** @var array<string,mixed> */
    private array $lastUpdate = [];
    private ?object $owner = null;
    /** @var list<array<string,mixed>> */
    private array $searches = [];
    /** The search finds nothing: no item matches the filters. */
    private bool $nothingFound = false;
    private bool $applyWrites = false;
    /** TASK-011: texts of the item's `curation:data` values. */
    private array $dataValues = [];
    /** @var \Closure(string,array):int counts for the «Currículo» site check (TASK-069) */
    private \Closure $siteCounts;

    /** Ids the ReaStateReader double answers as governed REA of the REA site (9). */
    private array $governedIds = [7, 8];
    private array $sites = [];
    private string $publishedOn = '';

    private $choiceApi;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/oer_controller_' . bin2hex(random_bytes(6));
        $this->siteCounts = static fn (string $resource, array $query): int => 0;
        $this->api = $this->createMock(Manager::class);
        $this->item = $this->createMock(ItemRepresentation::class);
        $this->item->method('id')->willReturn(7);
        $this->item->method('resourceClass')
            ->willReturn(new \Omeka\Api\Representation\ResourceClassRepresentation());
        $this->item->method('displayTitle')->willReturn('Course');
        $this->item->method('value')->willReturnCallback(function ($term, $options = []) {
            if ($term === WorkflowStatus::STATUS_TERM && $this->workflowStatus !== '') {
                $value = $this->createMock(ValueRepresentation::class);
                $value->method('value')->willReturn($this->workflowStatus);
                if ('' !== $this->publishedOn) {
                    $stamp = $this->createMock(ValueRepresentation::class);
                    $stamp->method('value')->willReturn($this->publishedOn);
                    $annotation = $this->createMock(\Omeka\Api\Representation\ValueAnnotationRepresentation::class);
                    $annotation->method('value')->willReturn($stamp);
                    $value->method('valueAnnotation')->willReturn($annotation);
                }
                return $value;
            }
            if (\OERManager\Service\Ai\StoredProposal::TERM === $term && !empty($options['all'])) {
                return array_map(function (string $text) {
                    $value = $this->createMock(ValueRepresentation::class);
                    $value->method('value')->willReturn($text);
                    return $value;
                }, $this->dataValues);
            }
            return $options['default'] ?? null;
        });
        $this->item->method('values')->willReturn([]);
        $this->item->method('sites')->willReturnCallback(fn (): array => $this->sites);
        $this->item->method('userIsAllowed')->willReturnCallback(fn ($privilege) => 'update' === $privilege
            && $this->canUpdate);
        $this->item->method('isPublic')->willReturnCallback(fn () => $this->isPublic);
        $this->item->method('owner')->willReturnCallback(fn () => $this->owner);
        $this->api->method('read')->willReturnCallback(function ($resource) {
            if ($this->missingItem) {
                throw new \RuntimeException('not readable');
            }
            if ($resource === 'jobs') {
                // Omeka 4.2 denies editor and reviewer any read of jobs.
                throw new PermissionDeniedException('jobs');
            }
            return new Response($this->item);
        });
        $this->api->method('search')->willReturnCallback(function ($resource, $query = []) {
            $this->searches[] = $query;
            return $this->nothingFound ? new Response([], 0) : new Response([$this->item], 1);
        });
        $this->api->method('update')->willReturnCallback(function ($resource = null, $id = null, $data = []) {
            if ($this->denyWrite) {
                throw new PermissionDeniedException('private');
            }
            if ($this->validationRefusal) {
                throw new \Omeka\Api\Exception\ValidationException('refused');
            }
            if ($this->missingFields) {
                throw $this->missingFieldsRefusal();
            }
            $this->updates++;
            $this->lastUpdate = $data;
            // Opt-in: the written state is what a re-read returns (TASK-070 `leftQueue`).
            if ($this->applyWrites && array_key_exists(WorkflowStatus::STATUS_TERM, $data)) {
                $this->workflowStatus = (string) ($data[WorkflowStatus::STATUS_TERM][0]['@value'] ?? '');
            }
            if ($this->applyWrites && array_key_exists('o:is_public', $data)) {
                $this->isPublic = (bool) $data['o:is_public'];
            }
            return new Response($this->item);
        });
        // TASK-098: its version, which the posts below carry, is computed from the text.
        $settings = new Settings();
        $settings->set('oermanager_declaration_text', 'Declaro que tengo los derechos.');
        $real = [
            'settings' => $settings,
            'proposalStore' => new ProposalStore($this->dir),
            'workflowService' => new WorkflowService($this->api, new CurationWriter($this->api)),
            'computedFilter' => new \OERManager\Service\ComputedFilter(),
            // TASK-069 (c): final, so a real instance over $this->siteCounts.
            'curriculumSite' => new \OERManager\Service\Curriculum\CurriculumSite(
                fn (string $resource, array $query): int => ($this->siteCounts)($resource, $query)
            ),
            // TASK-092: final, a real instance over $this->choiceApi.
            'configChoices' => new \OERManager\Service\ConfigChoices(
                $this->choiceApi = $this->createMock(Manager::class),
                new VocabEntries(43, fn (int $id): array => $this->licenceEntries)
            ),
            'reasonVocabularies' => new ReasonVocabularies(
                new VocabEntries(41, fn (int $id): array => $this->rejectTerms),
                new VocabEntries(42, fn (int $id): array => $this->discardTerms)
            ),
        ];
        $arguments = [];
        foreach ((new \ReflectionClass(IndexController::class))->getConstructor()->getParameters() as $param) {
            $name = $param->getName();
            $type = $param->getType()->getName();
            // UndoRouter is final: route over the same RecatalogService double
            // the tests stub, so recatalog-undo still reaches it.
            $arguments[] = $this->dependencies[$name] = $real[$name] ?? (UndoRouter::class === $type
                ? new UndoRouter($this->dependencies['recatalogService'], $this->dependencies['governanceService'])
                : $this->createMock($type));
        }
        $this->dependencies['reaSite']->method('governingSiteId')->willReturn(9);
        $this->dependencies['reaStateReader']->method('item')->willReturnCallback(
            fn (int $id): \OERManager\Service\Workflow\ReaState => in_array($id, $this->governedIds, true)
                ? new \OERManager\Service\Workflow\ReaState($id, 'lrmi:LearningResource', [9], null, false, 3)
                : \OERManager\Service\Workflow\ReaState::none()
        );
        $this->dependencies['jobLookup']->method('find')->willReturnCallback(fn () => $this->jobInfo);
        $this->dependencies['integrityChecker']->method('check')
            ->willReturnCallback(fn () => new IntegrityResult($this->issues));
        $this->dependencies['masterViewQuery']->method('buildSearchParams')->willReturn([]);
        $this->dependencies['masterViewQuery']->method('learningResourceItemSets')->willReturn([3 => 'Primaria']);
        $this->dependencies['resourceTypeVocab']->method('values')->willReturnCallback(fn (): array => $this->typeValues);
        $this->controller = new IndexController(...$arguments);
        $this->params = new class {
            public array $post = ['id' => 7, 'csrf' => 'valid', 'reason' => 'Revise',
                'declaration' => '437c73d697f2'];
            public array $query = [];
            public function fromPost($key = null, $default = null)
            {
                return $key === null ? $this->post : ($this->post[$key] ?? $default);
            }
            public function fromQuery($key = null, $default = null)
            {
                return $key === null ? $this->query : ($this->query[$key] ?? $default);
            }
        };
        $this->request = new class {
            public bool $post = true;
            public bool $ajax = true;
            public function isPost()
            {
                return $this->post;
            }
            public function isXmlHttpRequest()
            {
                return $this->ajax;
            }
        };
        $this->messages = new class {
            public array $messages = [];
            public function addError($message)
            {
                $this->messages[] = $message;
            }
            public function addSuccess($message)
            {
                $this->messages[] = $message;
            }
            public function addWarning($message)
            {
                $this->messages[] = $message;
            }
            public function addFormErrors($form)
            {
                $this->messages[] = 'invalid form';
            }
        };
        $route = new class {
            public function toRoute($route, $params = [])
            {
                return [$route, $params];
            }
            public function fromRoute($route, $params = [])
            {
                return isset($params['action']) ? $route . '/' . $params['action'] : $route;
            }
        };
        $this->controller->plugins = [
            'api' => $this->api, 'params' => $this->params, 'request' => $this->request,
            'response' => new \Laminas\Http\Response(), 'identity' => null,
            'redirect' => $route, 'url' => $route, 'messenger' => $this->messages,
            'browse' => new class {
                public function setDefaults($type)
                {
                }
            }, 'paginator' => null,
        ];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function data(string $action): array
    {
        return $this->controller->{$action . 'Action'}()->getVariables();
    }

    public function testMutationsRejectGetAndInvalidCsrf(): void
    {
        foreach (
            ['setVisibility', 'recatalogPreview', 'recatalogApply', 'recatalogLastEvent',
            'recatalogUndo', 'aiPropose', 'propose', 'rejectProposal', 'publishProposal',
            'governanceApply', 'discard', 'unpublish', 'reopen'] as $action
        ) {
            $this->request->post = false;
            $this->assertSame(['admin/oer-manager', []], $this->controller->{$action . 'Action'}());
        }
        foreach (['aiProposeStatus', 'aiProposeCancel'] as $action) {
            $this->assertSame('method', $this->data($action)['error']);
        }
        $this->request->post = true;
        $this->params->post['csrf'] = 'invalid';
        foreach (
            ['recatalogApply', 'recatalogUndo', 'aiPropose', 'aiProposeStatus', 'aiProposeCancel',
            'propose', 'rejectProposal', 'publishProposal', 'governanceApply',
            'discard', 'unpublish', 'reopen'] as $action
        ) {
            $this->assertSame('csrf', $this->data($action)['error']);
        }
        $this->assertSame('Invalid CSRF token', $this->data('setVisibility')['error']);
    }

    public function testTheOwnerWithdrawsAProposalAndAnyoneElseGetsForbidden(): void
    {
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = new class {
            public function id()
            {
                return 3;
            }
        };
        $result = $this->controller->withdrawProposalAction();
        $this->assertTrue($result->getVariable('updated'));
        $this->assertSame(1, $this->updates);

        $this->owner = new class {
            public function id()
            {
                return 4;
            }
        };
        $this->updates = 0;
        $result = $this->controller->withdrawProposalAction();
        $this->assertFalse($result->getVariable('updated'));
        $this->assertSame('not_owner', $result->getVariable('error'));
        $this->assertSame(
            \OERManager\Service\Workflow\ReaWritePolicy::message(\OERManager\Service\Workflow\ReaWritePolicy::NOT_OWNER),
            $result->getVariable('message')
        );
        $this->assertSame(403, $this->controller->plugins['response']->getStatusCode());
        $this->assertSame(0, $this->updates);
    }

    /** Spec G4 (R10): a transition never pulls an item that is not a governed REA into the workflow. */
    public function testWorkflowTransitionsAnswerNotFoundForAnItemThatIsNotAGovernedRea(): void
    {
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador', 'Curadora');
        $this->owner = $this->ownedBy(1);
        $this->governedIds = [];
        $statuses = [
            'propose' => '', 'withdrawProposal' => WorkflowStatus::PROPOSED,
            'rejectProposal' => WorkflowStatus::PROPOSED, 'publishProposal' => WorkflowStatus::PROPOSED,
            'discard' => WorkflowStatus::PROPOSED, 'unpublish' => WorkflowStatus::PUBLISHED,
            'reopen' => WorkflowStatus::DISCARDED,
        ];
        foreach ([true, false] as $ajax) {
            $this->request->ajax = $ajax;
            foreach ($statuses as $action => $status) {
                $this->workflowStatus = $status;
                $this->params->post = ['id' => 7, 'csrf' => 'valid', 'reason' => 'Revise',
                'declaration' => '437c73d697f2'];
                $result = $this->controller->{$action . 'Action'}();
                $this->assertSame(
                    $ajax ? 'not_found' : 'admin',
                    $ajax ? $result->getVariable('error') : $result[0],
                    $action
                );
                $this->assertSame(0, $this->updates, $action . ' writes nothing');
            }
        }
        // The same item, governed, goes through.
        $this->governedIds = [7];
        $this->request->ajax = true;
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertTrue($this->data('discard')['updated']);
    }

    /** R10: «Proponer» checks the native write permission on the server, before the workflow scope opens. */
    public function testAProposerWhoMayNotUpdateTheItemIsRefusedOnPropose(): void
    {
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = $this->ownedBy(4);
        $this->canUpdate = false;
        foreach ([true, false] as $ajax) {
            $this->request->ajax = $ajax;
            $this->controller->plugins['response'] = new \Laminas\Http\Response();
            $result = $this->controller->proposeAction();
            if ($ajax) {
                $this->assertFalse($result->getVariable('updated'));
                $this->assertSame('not_owner', $result->getVariable('error'));
                $this->assertSame(
                    \OERManager\Service\Workflow\ReaWritePolicy::message(
                        \OERManager\Service\Workflow\ReaWritePolicy::NOT_OWNER
                    ),
                    $result->getVariable('message')
                );
            }
            $this->assertSame(403, $this->controller->plugins['response']->getStatusCode());
            $this->assertSame(0, $this->updates);
        }
        $this->canUpdate = true;
        $this->request->ajax = true;
        $this->assertTrue($this->controller->proposeAction()->getVariable('updated'));
        $this->assertSame(1, $this->updates);
    }

    /** TASK-088: «Proponer» needs the responsible declaration, in both contracts. */
    public function testProposingWithoutTheDeclarationWritesNothing(): void
    {
        foreach ([null, '', 'an-older-text', ['x']] as $declaration) {
            $this->params->post['declaration'] = $declaration;
            foreach ([true, false] as $ajax) {
                $this->request->ajax = $ajax;
                $result = $this->controller->proposeAction();
                if ($ajax) {
                    $this->assertFalse($result->getVariable('updated'));
                    $this->assertSame('declaration_required', $result->getVariable('error'));
                    $this->assertStringContainsString('declaración', $result->getVariable('message'));
                }
                $this->assertSame(0, $this->updates);
            }
        }
    }

    /** ADR-0040: the module holds no text, so without a configured one nothing is asked nor recorded. */
    public function testWithoutAConfiguredDeclarationProposingAsksForNone(): void
    {
        $this->dependencies['settings']->set('oermanager_declaration_text', "  \n");
        unset($this->params->post['declaration']);
        $this->request->ajax = true;
        $this->assertTrue($this->controller->proposeAction()->getVariable('updated'));
        $this->assertStringNotContainsString('Declaración', json_encode($this->lastUpdate, JSON_UNESCAPED_UNICODE));
    }

    public function testWorkflowActionsReturnAjaxAndHtmlOutcomes(): void
    {
        foreach ([true, false] as $ajax) {
            $this->request->ajax = $ajax;
            foreach (
                [
                'propose' => '',
                'rejectProposal' => WorkflowStatus::PROPOSED,
                'publishProposal' => WorkflowStatus::PROPOSED,
                'discard' => WorkflowStatus::REJECTED,
                'unpublish' => WorkflowStatus::PUBLISHED,
                'reopen' => WorkflowStatus::DISCARDED,
                ] as $action => $status
            ) {
                $this->workflowStatus = $status;
                $result = $this->controller->{$action . 'Action'}();
                if ($ajax) {
                    $this->assertTrue($result->getVariable('updated'));
                } else {
                    $this->assertSame('admin/id', $result[0]);
                }
                $this->denyWrite = true;
                $result = $this->controller->{$action . 'Action'}();
                if ($ajax) {
                    $this->assertSame('denied', $result->getVariable('error'));
                } else {
                    $this->assertSame('admin/id', $result[0]);
                }
                $this->denyWrite = false;
                $this->missingItem = true;
                $result = $this->controller->{$action . 'Action'}();
                // Not to the master view: a proposer has no privilege there.
                $this->assertSame(
                    $ajax ? 'not_found' : 'admin',
                    $ajax ? $result->getVariable('error') : $result[0]
                );
                $this->missingItem = false;
                $this->params->post['csrf'] = 'bad';
                $result = $this->controller->{$action . 'Action'}();
                $this->assertSame($ajax ? 'csrf' : 'admin/id', $ajax ? $result->getVariable('error') : $result[0]);
                $this->params->post['csrf'] = 'valid';
            }
            $this->params->post['reason'] = '';
            foreach (['rejectProposal', 'discard', 'unpublish'] as $action) {
                $result = $this->controller->{$action . 'Action'}();
                $this->assertSame(
                    $ajax ? 'reason_required' : 'admin/id',
                    $ajax ? $result->getVariable('error') : $result[0],
                    $action
                );
            }
            $this->params->post['reason'] = 'Revise';
        }
    }

    private function missingFieldsRefusal(): \Omeka\Api\Exception\ValidationException
    {
        $store = new \Omeka\Stdlib\ErrorStore();
        foreach ($this->missingFields as $label) {
            $store->addError('o:resource_template_property', new \Omeka\Stdlib\Message(
                'The "%1$s" resource template requires a "%2$s" value',
                'REA',
                $label
            ));
        }
        $e = new \Omeka\Api\Exception\ValidationException();
        $e->setErrorStore($store);
        return $e;
    }

    /** TASK-102: the refusal of Omeka's template names the field on every path of the panel. */
    public function testAMissingRequiredFieldIsNamedInsteadOfAnUnexpectedError(): void
    {
        $this->missingFields = ['Licencia'];
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $refusal = \OERManager\Service\Curation\MissingRequiredFieldsException::from($this->missingFieldsRefusal());
        $this->dependencies['governanceService']->method('apply')->willThrowException($refusal);
        $this->dependencies['recatalogService']->method('apply')->willThrowException($refusal);
        $this->dependencies['recatalogService']->method('lastEvent')->willReturn(self::CURRICULUM_EVENT);
        $this->dependencies['recatalogService']->method('undo')->willThrowException($refusal);
        $this->request->ajax = true;
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->params->post['reason'] = 'Otro motivo';

        foreach (['rejectProposal', 'discard', 'governanceApply', 'recatalogApply', 'recatalogUndo'] as $action) {
            $result = $this->data($action);
            $this->assertFalse($result['updated'], $action);
            $this->assertSame('missing_required', $result['error'], $action);
            $this->assertStringContainsString('Licencia', $result['message'], $action);
        }
        $this->assertSame(0, $this->updates);
    }

    /** TASK-039: reject and discard take their reason from their own vocabulary. */
    public function testRejectAndDiscardTakeAReasonFromTheirVocabulary(): void
    {
        $this->rejectTerms = [['value' => 'Licencia ausente o incompatible']];
        $this->discardTerms = [['value' => 'Duplica un REA existente']];
        $this->request->ajax = true;

        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->params->post['reason'] = 'texto libre';
        $this->assertSame('reason_invalid', $this->data('rejectProposal')['error']);
        $this->params->post['reason'] = '';
        $this->assertSame('reason_required', $this->data('rejectProposal')['error']);
        $this->assertSame(0, $this->updates, 'nothing is written for an invalid reason');

        $this->params->post['reason'] = ' Licencia ausente o incompatible ';
        $this->params->post['detail'] = str_repeat('d', 250);
        $this->assertTrue($this->data('rejectProposal')['updated']);
        $note = $this->lastUpdate[WorkflowStatus::NOTE_TERM];
        $this->assertSame(['customvocab:41', 'literal'], array_column($note, 'type'));
        $this->assertSame(['Licencia ausente o incompatible', str_repeat('d', 200)], array_column($note, '@value'));

        $this->workflowStatus = WorkflowStatus::REJECTED;
        $this->params->post['detail'] = '';
        $this->assertSame('reason_invalid', $this->data('discard')['error'], 'each action has its own list');
        $this->params->post['reason'] = 'Duplica un REA existente';
        $this->assertTrue($this->data('discard')['updated']);
        $this->assertSame(['customvocab:42'], array_column($this->lastUpdate[WorkflowStatus::NOTE_TERM], 'type'));

        // «Despublicar» stays free text.
        $this->workflowStatus = WorkflowStatus::PUBLISHED;
        $this->params->post['reason'] = 'Licencia dudosa';
        $this->assertTrue($this->data('unpublish')['updated']);
        $this->assertSame(['literal'], array_column($this->lastUpdate[WorkflowStatus::NOTE_TERM], 'type'));
    }

    public function testTheDrawerOffersTheTermsOfEachVocabulary(): void
    {
        $this->params->query = ['id' => 7];
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->dependencies['itemPanelData']->method('forItem')->willReturn([]);
        $this->dependencies['acl']->method('userIsAllowed')->willReturn(true);
        $this->rejectTerms = [['value' => 'Otro motivo']];
        $view = $this->controller->drawerDetailsAction();
        $this->assertSame(['Otro motivo'], $view->getVariable('rejectReasons'));
        $this->assertNull($view->getVariable('discardReasons'), 'no terms: free text');
    }

    public function testBrowseSearchAndComputedFilters(): void
    {
        $view = $this->controller->indexAction();
        $this->assertSame([$this->item], $view->getVariable('items'));
        $this->assertFalse($view->getVariable('aiEnabled'));
        $this->params->query = ['integrity' => 'ok', 'alignment' => 'partial'];
        $this->assertSame([], $this->controller->indexAction()->getVariable('items'));
        $this->params->query = ['integrity' => 'ok'];
        $this->assertSame([$this->item], $this->controller->indexAction()->getVariable('items'));
        $this->params->query = ['stage' => 1, 'subject' => 2];
        $this->assertSame(
            ['stage' => 'Course', 'subject' => 'Course'],
            $this->controller->searchAction()->getVariable('resourceFilterTitles')
        );
        $this->assertSame([3 => 'Primaria'], $this->controller->searchAction()->getVariable('itemSets'));
        $this->missingItem = true;
        $this->assertSame([], $this->controller->searchAction()->getVariable('resourceFilterTitles'));
    }

    public function testIndexExposesTheMatchingTotalAndTheBatchPermission(): void
    {
        $this->dependencies['acl']->method('userIsAllowed')->willReturn(true);

        $view = $this->controller->indexAction();

        $this->assertSame(1, $view->getVariable('totalResults'));
        $this->assertTrue($view->getVariable('canBatchGovernance'));
    }

    public function testVisibilityAndTermSearch(): void
    {
        $this->governedIds = [8];
        $session = new \Laminas\Session\Container('OERManager');
        $session->visibilityCsrfToken = 'visibility';
        $this->params->post = [
            'resource_ids' => [7, 7, '0'], 'oer_visibility_csrf' => 'visibility', 'is_public' => '1',
        ];
        $this->assertSame([7], $this->data('setVisibility')['updated']);
        $this->assertSame('', $this->data('setVisibility')['message']);
        $this->denyWrite = true;
        $this->assertSame([7], $this->data('setVisibility')['denied']);
        $this->denyWrite = false;
        $this->updates = 0;
        $this->params->post = [
            'resource_ids' => [7, 8], 'oer_visibility_csrf' => 'visibility', 'is_public' => '1',
        ];
        $data = $this->data('setVisibility');
        $this->assertSame([7], $data['updated']);
        $this->assertSame([8], $data['skipped']);
        $this->assertStringContainsString('flujo de curación', $data['message']);
        $this->assertSame(1, $this->updates, 'the governed REA never reaches the API');
        $this->validationRefusal = true;
        $this->assertSame([7], $this->data('setVisibility')['denied'], 'a layer-3 refusal is not a 500');
        $this->validationRefusal = false;
        foreach (
            [
            'etapa' => 'searchEtapas',
            'dcterms:relation' => 'searchAxes',
            'schema:about' => 'searchDimension',
            ] as $dimension => $method
        ) {
            $this->dependencies['curriculumSearch']->method($method)->willReturn([['id' => 7]]);
            $this->params->query = ['dimension' => $dimension, 'q' => 'course'];
            $this->assertSame([['id' => 7]], $this->data('searchTerms')['results']);
        }
    }

    /**
     * TASK-065 B8 addendum: «Explorar cursos» and «Ver materias» list the
     * children of ONE parent with no text. Bounded (NFR-004): a browse without
     * a parent is refused, except for the stages, which are a handful.
     */
    public function testSearchTermsBrowseListsTheChildrenOfAParentOnly(): void
    {
        $search = $this->dependencies['curriculumSearch'];
        $calls = [];
        $search->method('searchDimension')->willReturnCallback(
            function (string $dimension, string $text, array $context, int $limit) use (&$calls) {
                $calls[] = [$dimension, $text, $context['etapa'], $context['level'], $limit];
                return [['id' => 9]];
            }
        );
        $search->method('searchEtapas')->willReturnCallback(function (string $text, int $limit) use (&$calls) {
            $calls[] = ['etapa', $text, $limit];
            return [['id' => 1]];
        });

        $this->params->query = ['dimension' => 'schema:about', 'q' => 'ignored', 'browse' => '1', 'level' => '40'];
        $this->assertSame([['id' => 9]], $this->data('searchTerms')['results']);
        $this->params->query = ['dimension' => 'lrmi:educationalLevel', 'browse' => '1', 'etapa' => ['3']];
        $this->assertSame([['id' => 9]], $this->data('searchTerms')['results']);
        $this->params->query = ['dimension' => 'etapa', 'browse' => '1'];
        $this->assertSame([['id' => 1]], $this->data('searchTerms')['results']);

        $this->assertSame([
            ['schema:about', '', null, '40', 100],
            ['lrmi:educationalLevel', '', ['3'], null, 100],
            ['etapa', '', 100],
        ], $calls);

        // No parent: refused without a query.
        $calls = [];
        foreach ([[], ['level' => ''], ['level' => ['x', '0']]] as $parent) {
            $this->params->query = ['dimension' => 'schema:about', 'browse' => '1'] + $parent;
            $data = $this->data('searchTerms');
            $this->assertSame([], $data['results']);
            $this->assertSame('parent_required', $data['error']);
        }
        $this->assertSame([], $calls);
    }

    /** TASK-077: the wizard lists the thematic axes to tick, without a search text. */
    public function testSearchTermsBrowseListsTheAxes(): void
    {
        $this->dependencies['curriculumSearch']->expects($this->once())->method('searchAxes')
            ->with('', 100)->willReturn([['id' => 70]]);
        $this->params->query = ['dimension' => 'dcterms:relation', 'browse' => '1'];
        $this->assertSame([['id' => 70]], $this->data('searchTerms')['results']);
    }

    /** TASK-086: with the chosen course subjects, only the axes they suggest. */
    public function testBrowsingTheAxesOfACourseSubjectSuggests(): void
    {
        $search = $this->dependencies['curriculumSearch'];
        $search->expects($this->never())->method('searchAxes');
        $search->expects($this->once())->method('suggestAxes')->with([80, 81])->willReturn([['id' => 5]]);
        $this->params->query = ['dimension' => 'dcterms:relation', 'browse' => '1', 'about' => ['80', '81', 'x']];
        $this->assertSame([['id' => 5]], $this->data('searchTerms')['results']);
    }

    public function testCurriculumTreeValidatesEachCourseSubjectAndMarksRetiredLinks(): void
    {
        $terms = $this->dependencies['curriculumTerms'];
        $tree = ['subject' => ['id' => 500, 'title' => 'Matemáticas · 1º ESO'],
            'lrmi:teaches' => [], 'lrmi:assesses' => []];
        $asked = [];
        $terms->method('courseSubjectTree')->willReturnCallback(function (int $id) use ($tree, &$asked) {
            $asked[] = $id;
            return 500 === $id ? $tree : null;
        });
        $retiredAsked = [];
        $terms->method('retiredTerms')->willReturnCallback(function (array $ids) use (&$retiredAsked) {
            $retiredAsked[] = $ids;
            return in_array(60, $ids, true) ? [['id' => 60, 'title' => 'Viejo', 'replacedBy' => []]] : [];
        });

        // Read only: works on GET, needs no CSRF.
        $this->request->post = false;
        $this->params->query = ['about' => ['500', 'x', '77', '500', '-1'], 'linked' => ['60', '61']];
        $data = $this->data('curriculumTree');
        $this->assertSame([$tree], $data['trees']);
        $this->assertSame([77], $data['invalid']);
        $this->assertSame([['id' => 60, 'title' => 'Viejo', 'replacedBy' => []]], $data['retired']);
        $this->assertSame([500, 77], $asked);
        $this->assertSame([[60, 61]], $retiredAsked);

        // A scalar id works; no course subject means no tree, retired still checked.
        $this->params->query = ['about' => '500'];
        $this->assertCount(1, $this->data('curriculumTree')['trees']);
        $this->params->query = ['linked' => '60'];
        $data = $this->data('curriculumTree');
        $this->assertSame([], $data['trees']);
        $this->assertSame(60, $data['retired'][0]['id']);

        // Bounded: too many course subjects are refused without a query.
        $asked = [];
        $this->params->query = ['about' => range(1, 11)];
        $data = $this->data('curriculumTree');
        $this->assertSame('too_many', $data['error']);
        $this->assertSame([], $asked);
        // Linked ids are capped.
        $retiredAsked = [];
        $this->params->query = ['linked' => range(1, 600)];
        $this->data('curriculumTree');
        $this->assertCount(500, $retiredAsked[0]);
    }

    public function testRecatalogPayloadAndExceptionMapping(): void
    {
        $this->controller->plugins['identity'] = $this->user(1, 'global_admin');
        $this->params->post['alignment'] = ['lrmi:teaches' => [1], 'unknown' => [2]];
        $this->params->post['justification'] = ['lrmi:teaches' => [1 => str_repeat('x', 220), -1 => 'discard']];
        $this->dependencies['recatalogService']->expects($this->once())
            ->method('preview')->with(7, ['lrmi:teaches' => [1]])->willReturn(['preview']);
        $this->assertSame(['preview'], $this->data('recatalogPreview')['diff']);
        $this->dependencies['recatalogService']->method('apply')->willReturn(['updated' => true]);
        $this->dependencies['recatalogService']->method('lastEvent')->willReturn(self::CURRICULUM_EVENT);
        $this->dependencies['recatalogService']->method('undo')->willReturn(['updated' => true]);
        $this->assertTrue($this->data('recatalogApply')['updated']);
        $this->assertTrue($this->data('recatalogUndo')['updated']);
    }

    public function testRecatalogErrorsAreSanitized(): void
    {
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $this->dependencies['recatalogService']->method('lastEvent')->willReturn(self::CURRICULUM_EVENT);
        foreach (['apply' => 'recatalogApply', 'undo' => 'recatalogUndo'] as $method => $action) {
            $errors = [
                new PermissionDeniedException(), new \RuntimeException('invalid targets'), new \Exception('secret'),
            ];
            $this->dependencies['recatalogService']->method($method)->willReturnCallback(function () use (&$errors) {
                throw array_shift($errors);
            });
            foreach (['denied', 'invalid targets', 'unexpected'] as $error) {
                $this->assertSame($error, $this->data($action)['error']);
            }
        }
    }

    public function testGovernanceApplyCollectsPostedFieldsAndPassesErrorsThrough(): void
    {
        $this->params->post['governance'] = [
            'dcterms:creator' => ['Ana Pérez', '  ', 'Luis'],
            'dcterms:license' => '',
        ];
        $this->dependencies['governanceService']->expects($this->once())
            ->method('apply')
            ->with(7, ['dcterms:license' => [], 'dcterms:creator' => ['Ana Pérez', 'Luis']], 'unknown')
            ->willReturn(['updated' => false, 'errors' => ['dcterms:license' => 'not-http-uri']]);
        $result = $this->data('governanceApply');
        $this->assertFalse($result['updated']);
        $this->assertSame(['dcterms:license' => 'not-http-uri'], $result['errors']);
    }

    /** ADR-0026 (R10): an item that is not a governed REA is, for the panel, one that does not exist. */
    public function testThePanelNeitherReadsNorChangesAnItemThatIsNotAGovernedRea(): void
    {
        $this->controller->plugins['identity'] = $this->user(3, 'rea_curador');
        $this->owner = $this->ownedBy(3);
        $this->params->query = ['id' => '7'];
        $settings = $this->dependencies['settings'];
        $settings->set(LlmSettings::ENABLED, true);
        $settings->set(LlmSettings::MODEL, 'model');
        $settings->set('oermanager_publication_record', true);
        $this->governedIds = [];

        $this->dependencies['governanceService']->expects($this->never())->method('apply');
        $this->dependencies['recatalogService']->expects($this->never())->method('apply');
        $this->dependencies['jobDispatcher']->expects($this->never())->method('dispatch');
        foreach (['governanceApply', 'recatalogApply', 'recatalogUndo', 'aiPropose'] as $action) {
            $this->assertSame('not_found', $this->data($action)['error'], $action);
        }
        $this->assertNull($this->controller->drawerDetailsAction()->getVariable('panel'));
        $this->controller->publicationRecordAction();
        $this->assertSame(404, $this->controller->plugins['response']->getStatusCode());
    }

    public function testGovernanceApplyErrorsAreSanitized(): void
    {
        $errors = [new PermissionDeniedException(), new \RuntimeException('bad uri'), new \Exception('secret')];
        $this->dependencies['governanceService']->method('apply')->willReturnCallback(function () use (&$errors) {
            throw array_shift($errors);
        });
        foreach (['denied', 'bad uri', 'unexpected'] as $error) {
            $this->assertSame($error, $this->data('governanceApply')['error']);
        }
    }

    public function testGovernanceApplySuccessRereadsAndMergesIntegrity(): void
    {
        $this->dependencies['governanceService']->method('apply')->willReturn([
            'updated' => true,
            'event' => ['when' => 'today', 'summary' => 'Gobernanza · dcterms:license +1'],
        ]);
        $this->dependencies['governanceService']->method('read')
            ->willReturn(['values' => ['dcterms:license' => []]]);
        $this->issues = [[
            'severity' => 'warning', 'code' => 'missing', 'field' => 'license', 'message' => 'Falta licencia',
        ]];
        $result = $this->data('governanceApply');
        $this->assertTrue($result['updated']);
        $this->assertSame(['dcterms:license' => []], $result['values']);
        $this->assertSame($this->issues, $result['integrity']['issues']);
        $this->assertSame(['when' => 'today', 'summary' => 'Gobernanza · dcterms:license +1'], $result['event']);
    }

    public function testGovernanceApplyRereadFailureAfterWriteIsSanitized(): void
    {
        $this->dependencies['governanceService']->method('apply')->willReturn(['updated' => true]);
        $this->missingItem = true;
        $this->assertSame('unexpected', $this->data('governanceApply')['error']);
    }

    public function testHistoryOmitsPrivateEventPayload(): void
    {
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $this->dependencies['recatalogService']->method('lastEvent')->willReturn([
            'when' => 'today', 'contributor' => 'Curator', 'summary' => 'Changed', 'payload' => 'private',
        ]);
        $this->assertSame(
            ['when' => 'today', 'contributor' => 'Curator', 'summary' => 'Changed'],
            $this->data('recatalogLastEvent')['event']
        );
        $this->assertNull($this->data('drawerHistory')['history']);
        $this->params->query = ['id' => 7];
        $this->dependencies['recatalogService']->method('history')->willReturn([['summary' => 'Changed']]);
        $this->assertSame([['summary' => 'Changed']], $this->data('drawerHistory')['history']);
        $this->missingItem = true;
        $this->assertNull($this->data('drawerHistory')['history']);
    }

    public function testAiGuardsDispatchPollingAndCancellation(): void
    {
        $this->assertSame('disabled', $this->data('aiPropose')['error']);
        $settings = $this->dependencies['settings'];
        $settings->set(LlmSettings::ENABLED, true);
        $this->assertSame('disabled', $this->data('aiPropose')['error']);
        $settings->set(LlmSettings::MODEL, 'model');
        $settings->set(LlmSettings::PROVIDER, LlmSettings::PROVIDER_OPENAI);
        $this->assertSame('disabled', $this->data('aiPropose')['error']);
        $settings->set(LlmSettings::BASE_URL, 'https://example.test');
        $this->params->post['id'] = 0;
        $this->assertSame('id', $this->data('aiPropose')['error']);
        $this->params->post['id'] = 7;
        $this->missingItem = true;
        $this->assertSame('not_found', $this->data('aiPropose')['error']);
        $this->missingItem = false;
        $this->dependencies['jobDispatcher']->method('dispatch')->willReturn(new \Omeka\Entity\Job());
        $this->assertSame(1, $this->data('aiPropose')['jobId']);
        $this->controller->plugins['identity'] = $this->curator(3);
        foreach (['aiProposeStatus', 'aiProposeCancel'] as $action) {
            $this->assertSame('id', $this->data($action)['error']);
            $this->params->post['jobId'] = 7;
            $saved = $this->jobInfo;
            $this->jobInfo = null;
            $this->assertSame('not_found', $this->data($action)['error']);
            $this->jobInfo = $saved;
            if ($action === 'aiProposeStatus') {
                $this->assertSame('in_progress', $this->data($action)['status']);
                $this->dependencies['proposalStore']->write(7, ['status' => 'in_progress']);
                $this->assertSame('job_died', $this->data($action)['code']);
                $this->dependencies['proposalStore']->write(7, ['status' => 'completed']);
                $this->assertSame('completed', $this->data($action)['status']);
            } else {
                $this->assertTrue($this->data($action)['stopped']);
            }
            unset($this->params->post['jobId']);
        }
    }

    /** A logged-in user with a role (TASK-035: the re-cataloguing rule reads it). */
    private function user(int $id, string $role, string $name = 'Admin'): object
    {
        return new class ($id, $role, $name) {
            public function __construct(private int $id, private string $role, private string $name)
            {
            }

            public function getId()
            {
                return $this->id;
            }

            public function getRole()
            {
                return $this->role;
            }

            public function getName()
            {
                return $this->name;
            }
        };
    }

    /** Owner of the item in the fixture (`owner()->id()`). */
    private function ownedBy(int $id): object
    {
        return new class ($id) {
            public function __construct(private int $id)
            {
            }

            public function id()
            {
                return $this->id;
            }
        };
    }

    private function curator(int $id): object
    {
        return new class ($id) {
            public function __construct(private int $id)
            {
            }

            public function getId()
            {
                return $this->id;
            }
        };
    }

    public function testAiProposeJobsAreServedAndStoppedOnlyForTheirOwner(): void
    {
        $this->params->post['jobId'] = 7;
        $this->dependencies['jobDispatcher']->expects($this->never())->method('stop');
        $refused = [
            'another owner' => [$this->curator(99), ['ownerId' => 3]],
            'no identity' => [null, []],
            'ownerless job' => [$this->curator(3), ['ownerId' => null]],
            'another job class' => [$this->curator(3), ['class' => \OERManager\Job\GovernanceBatchJob::class]],
        ];
        $base = $this->jobInfo;
        foreach ($refused as $case => [$identity, $override]) {
            $this->controller->plugins['identity'] = $identity;
            $this->jobInfo = $override + $base;
            $this->assertSame('not_found', $this->data('aiProposeStatus')['error'], $case);
            $this->assertSame('not_found', $this->data('aiProposeCancel')['error'], $case);
        }
    }

    /**
     * `ai-evaluate` made up to 50 paid proposals on a GET without a CSRF token,
     * so a link could spend the budget. The measure lives in the CLI harness
     * test/container/evaluation-set.php.
     */
    public function testNoActionCallsTheLlmOnAGetRequest(): void
    {
        $this->assertFalse(method_exists(IndexController::class, 'aiEvaluateAction'));
        $this->assertFalse(property_exists(IndexController::class, 'aiCataloguer'));
    }

    public function testConfigGetAndValidAndInvalidSubmissions(): void
    {
        $form = $this->getMockBuilder(\OERManager\Form\ConfigForm::class)->onlyMethods(['isValid'])->getMock();
        $form->init();
        $valid = true;
        $form->method('isValid')->willReturnCallback(static function () use (&$valid) {
            return $valid;
        });
        $this->dependencies['formElementManager']->method('get')->willReturn($form);
        $this->request->post = false;
        $this->assertSame($form, $this->controller->configAction()->getVariable('form'));
        $this->assertSame('valid', $this->controller->configAction()->getVariable('resyncCsrf'));
        $this->request->post = true;
        $this->params->post = [];
        $this->assertSame(['admin/oer-manager', ['action' => 'config']], $this->controller->configAction());
        $valid = false;
        $this->assertSame($form, $this->controller->configAction()->getVariable('form'));
        $this->assertContains('invalid form', $this->messages->messages);
    }

    /**
     * TASK-064 (ADR-0022, ADR-0006): the curriculum is one item set, by id,
     * accepted only if its identifier is `<base>id/curriculo`; left empty, the
     * single such item set is detected and stored.
     */
    /**
     * «Mis propuestas» (ADR-0023 §3): the user's own REA with status and
     * reason, without the master view. No identity, nothing listed.
     */
    public function testMyProposalsListsOnlyTheUsersOwnReas(): void
    {
        $this->controller->plugins['paginator'] = new class {
            public function __invoke($total)
            {
            }
        };
        $view = $this->controller->myProposalsAction();
        $this->assertSame([], $view->getVariable('items'));

        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = new class {
            public function id()
            {
                return 3;
            }
        };
        $this->workflowStatus = WorkflowStatus::REJECTED;
        $view = $this->controller->myProposalsAction();
        $this->assertSame(true, $view->getVariable('rights')[7]['mayEdit']);
        $this->assertSame(false, $view->getVariable('rights')[7]['mayWithdraw']);
        // A proposal still in the queue is not editable by its proposer: they withdraw it.
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $view = $this->controller->myProposalsAction();
        $this->assertSame(false, $view->getVariable('rights')[7]['mayEdit']);
        $this->assertSame(true, $view->getVariable('rights')[7]['mayWithdraw']);
        $this->workflowStatus = WorkflowStatus::REJECTED;
        $view = $this->controller->myProposalsAction();
        $this->assertSame('oer-manager/admin/index/my-proposals', $view->getTemplate());
        $this->assertSame([$this->item], $view->getVariable('items'));
        $this->assertSame(1, $view->getVariable('total'));
        // TASK-035 §3: the page opens the same panel, whose re-cataloguer posts with this token.
        $this->assertNotSame('', (string) $view->getVariable('recatalogCsrf'));
    }

    /** TASK-113: the owner of a published REA sees its use, and its record when it is offered. */
    public function testTheOwnerSeesTheUseAndTheRecordOfAPublishedRea(): void
    {
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = new class {
            public function id()
            {
                return 3;
            }
        };
        $this->workflowStatus = WorkflowStatus::PUBLISHED;
        $this->isPublic = true;
        $this->params->query = ['id' => '7'];
        $rights = fn (): array => $this->controller->myProposalsRowAction()->getVariables();
        $this->assertNull($rights()['usage'], 'no page on the site, nothing to count');

        $this->sites = [9 => new class {
            public function isPublic(): bool
            {
                return true;
            }
            public function slug(): string
            {
                return 'rea';
            }
        }];
        $totals = null;
        $this->dependencies['usageCounter']->method('totals')
            ->willReturnCallback(static function () use (&$totals): ?array {
                return $totals;
            });
        $this->assertNull($rights()['usage'], 'not counted');
        $totals = [];
        $this->assertSame(['open' => 0, 'download' => 0], $rights()['usage']);
        $totals = [7 => ['open' => 4, 'download' => 1]];
        $this->assertSame(['open' => 4, 'download' => 1], $rights()['usage']);
        $this->assertNull($rights()['recordUrl']);
        $this->controller->publicationRecordAction();
        $this->assertSame(404, $this->controller->plugins['response']->getStatusCode(), 'not offered');

        // This REA has no date of publication, so there is nothing to certify either.
        $this->dependencies['settings']->set('oermanager_publication_record', true);
        $this->assertNull($rights()['recordUrl']);
        $this->publishedOn = '2026-10-02T10:00:00+00:00';
        $this->assertStringEndsWith('publication-record?id=7', $rights()['recordUrl']);
        $view = $this->controller->publicationRecordAction();
        $this->assertTrue($view->terminal());
        $this->assertSame('2026-10-02', $view->getVariable('when')->format('Y-m-d'));

        // Somebody else's REA: as if it did not exist.
        $this->controller->plugins['identity'] = $this->user(4, 'rea_curador');
        $this->assertSame($this->controller->plugins['response'], $this->controller->publicationRecordAction());
    }

    /** TASK-094: one row, as the page renders it, for the REA changed in the drawer. */
    public function testTheRowSaysWhetherTheReaStillMatchesTheFilters(): void
    {
        $this->controller->plugins['identity'] = $this->user(3, 'rea_curador');
        $filters = [];
        $this->dependencies['masterViewQuery']->method('buildSearchParams')->willReturnCallback(
            function (array $query) use (&$filters): array {
                $filters = $query;
                return [];
            }
        );
        $this->params->query = ['id' => '7', 'title' => 'Course', 'page' => '4', 'sort_by' => 'created'];
        $view = $this->controller->rowAction();
        $this->assertSame('oer-manager/admin/index/row', $view->getTemplate());
        $this->assertTrue($view->terminal());
        $this->assertSame($this->item, $view->getVariable('item'));
        $this->assertSame('ok', $view->getVariable('integrityStatus'));
        $this->assertTrue($view->getVariable('matchesFilter'));
        // The filters, narrowed to the one REA, wherever it falls in the list.
        $this->assertSame([7], end($this->searches)['id']);
        $this->assertSame('Course', $filters['title']);
        $this->assertSame([], array_intersect_key($filters, ['page' => 1, 'sort_by' => 1, 'sort_order' => 1]));

        // The filters the search itself applies: title, status, licence...
        $this->nothingFound = true;
        $this->assertFalse($this->controller->rowAction()->getVariable('matchesFilter'));
        $this->nothingFound = false;

        // A computed filter: the REA has no issues left.
        $this->params->query = ['id' => '7', 'integrity' => 'warning'];
        $this->assertFalse($this->controller->rowAction()->getVariable('matchesFilter'));
        $this->issues = [['severity' => 'warning', 'code' => 'x', 'field' => 'y', 'message' => 'z']];
        $this->assertTrue($this->controller->rowAction()->getVariable('matchesFilter'));
    }

    public function testTheRowOfAReaThatLeftTheQueueNoLongerMatches(): void
    {
        $this->controller->plugins['identity'] = $this->user(3, 'rea_curador');
        $ids = [5, 7];
        $this->dependencies['idConstraintResolver']->method('resolve')->willReturnCallback(
            function () use (&$ids): array {
                return $ids;
            }
        );
        $this->params->query = ['id' => '7', 'status' => 'queue'];
        $this->assertTrue($this->controller->rowAction()->getVariable('matchesFilter'));
        $ids = [5];
        $this->assertFalse($this->controller->rowAction()->getVariable('matchesFilter'));
    }

    public function testARowThatCannotBeReadIsNotFound(): void
    {
        $this->controller->plugins['identity'] = $this->user(3, 'rea_curador');
        $this->params->query = ['id' => '7'];
        $this->missingItem = true;
        foreach (['row', 'myProposalsRow'] as $action) {
            $this->controller->plugins['response'] = new \Laminas\Http\Response();
            $this->assertSame(404, $this->controller->{$action . 'Action'}()->getStatusCode(), $action);
        }
    }

    public function testTheProposalsRowIsOnlyForTheOwner(): void
    {
        // A curator reads any REA, but this page lists only their own.
        $this->controller->plugins['identity'] = $this->user(3, 'rea_curador');
        $this->params->query = ['id' => '7'];
        $this->assertSame(404, $this->controller->myProposalsRowAction()->getStatusCode());

        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = new class {
            public function id()
            {
                return 3;
            }
        };
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $view = $this->controller->myProposalsRowAction();
        $this->assertSame('oer-manager/admin/index/my-proposals-row', $view->getTemplate());
        $this->assertFalse($view->getVariable('mayEdit'));
        $this->assertTrue($view->getVariable('mayWithdraw'));
        $this->assertNotSame('', (string) $view->getVariable('recatalogCsrf'));
    }

    /** TASK-076, TASK-085: a global administrator's action; POST with a valid token only. */
    public function testResyncDerivedNeedsPostAndCsrf(): void
    {
        $config = ['admin/oer-manager', ['action' => 'config']];
        $dispatched = [];
        $this->dependencies['jobDispatcher']->method('dispatch')->willReturnCallback(
            static function ($class) use (&$dispatched) {
                $dispatched[] = $class;
                return new \Omeka\Entity\Job();
            }
        );

        $this->request->post = false;
        $this->assertSame($config, $this->controller->resyncDerivedAction());
        $this->request->post = true;
        $this->params->post['csrf'] = 'invalid';
        $this->assertSame($config, $this->controller->resyncDerivedAction());
        $this->assertSame([], $dispatched);

        $this->params->post['csrf'] = 'valid';
        $this->assertSame($config, $this->controller->resyncDerivedAction());
        $this->assertSame([\OERManager\Job\ResyncDerivedValues::class], $dispatched);
    }

    public function testResyncDerivedReportsADispatchFailure(): void
    {
        $this->dependencies['jobDispatcher']->method('dispatch')->willThrowException(new \RuntimeException('down'));
        $this->params->post['csrf'] = 'valid';
        $this->assertSame(['admin/oer-manager', ['action' => 'config']], $this->controller->resyncDerivedAction());
        $this->assertContains('No se pudo lanzar el recálculo de los valores derivados.', $this->messages->messages);
    }

    /** TASK-067: the REA site is validated on save, and the page says when the rule is off. */
    public function testConfigValidatesTheReaSite(): void
    {
        $form = $this->getMockBuilder(\OERManager\Form\ConfigForm::class)->onlyMethods(['isValid'])->getMock();
        $form->init();
        $form->method('isValid')->willReturn(true);
        $this->dependencies['formElementManager']->method('get')->willReturn($form);
        $this->dependencies['reaSite']->method('exists')->willReturnCallback(static fn (int $id): bool => 1 === $id);
        $settings = $this->dependencies['settings'];
        $off = 'Sin sitio REA configurado: el aviso «Recurso educativo sin sitio REA» no se evalúa.';

        $this->request->post = false;
        $this->controller->configAction();
        $this->assertContains($off, array_map('strval', $this->messages->messages));

        $this->request->post = true;
        $this->params->post = [\OERManager\Service\ReaSite::SETTING => '1'];
        $this->controller->configAction();
        $this->assertSame(1, $settings->get(\OERManager\Service\ReaSite::SETTING));

        $this->params->post = [\OERManager\Service\ReaSite::SETTING => '99'];
        $this->controller->configAction();
        $this->assertSame(1, $settings->get(\OERManager\Service\ReaSite::SETTING));
        $this->assertContains('El sitio 99 no existe: no se guarda como sitio REA.', array_map('strval', $this->messages->messages));
    }

    /** TASK-092: the drop-downs are filled, a rejected form keeps what was chosen, a failed list is said. */
    public function testConfigOffersNamesAndKeepsWhatWasChosen(): void
    {
        $site = \OERManager\Service\ReaSite::SETTING;
        $form = $this->getMockBuilder(\OERManager\Form\ConfigForm::class)->onlyMethods(['isValid'])->getMock();
        $form->init();
        $form->method('isValid')->willReturn(false);
        $this->dependencies['formElementManager']->method('get')->willReturn($form);
        $this->choiceApi->method('search')->willReturnCallback(static function (string $resource): Response {
            if ('custom_vocabs' === $resource) {
                throw new \RuntimeException('CustomVocab is not active');
            }
            return new Response('sites' === $resource ? [1 => 'REA'] : []);
        });
        $this->dependencies['settings']->set($site, 98);

        $this->request->post = false;
        $this->controller->configAction();
        $options = $form->get($site)->getValueOptions();
        $this->assertSame('REA', $options[1]);
        $this->assertArrayHasKey(98, $options['stored']['options']);
        $this->assertContains(
            'No se han podido leer los vocabularios de Custom Vocab: comprueba que el módulo está activo. '
                . 'Los valores guardados se conservan.',
            array_map('strval', $this->messages->messages)
        );

        $this->request->post = true;
        $this->params->post = [$site => '97'];
        $this->controller->configAction();
        $this->assertArrayHasKey(97, $form->get($site)->getValueOptions()['stored']['options']);
    }

    /** TASK-082: a line the wizard would ignore is named on the configuration page. */
    public function testConfigWarnsAboutTypeExtensionsThatSuggestNothing(): void
    {
        $form = new \OERManager\Form\ConfigForm();
        $form->init();
        $this->dependencies['formElementManager']->method('get')->willReturn($form);
        $this->dependencies['settings']->set('oermanager_resource_type_extensions', "pdf = Documento\nodt = Texto\nmal");
        $this->request->post = false;
        $bad = 'Tipo sugerido según el fichero: no se entiende la línea «mal», o repite una extensión.';
        $unknown = 'Tipo sugerido según el fichero: «Texto» no está en el vocabulario de tipos de recurso.';

        $this->controller->configAction();
        $messages = array_map('strval', $this->messages->messages);
        $this->assertContains($bad, $messages);
        $this->assertNotContains($unknown, $messages, 'without a vocabulary there is nothing to compare with');

        $this->typeValues = ['Documento'];
        $this->controller->configAction();
        $this->assertContains($unknown, array_map('strval', $this->messages->messages));
    }

    /**
     * TASK-069 (c): under IsolatedSites the «Currículo» site is validated on
     * save, and the page warns when it is missing or the curriculum is outside.
     */
    public function testConfigValidatesTheCurriculumSiteAndWarnsWhatIsOutside(): void
    {
        $site = \OERManager\Service\Curriculum\CurriculumSite::SETTING;
        $form = $this->getMockBuilder(\OERManager\Form\ConfigForm::class)->onlyMethods(['isValid'])->getMock();
        $form->init();
        $form->method('isValid')->willReturn(true);
        $this->dependencies['formElementManager']->method('get')->willReturn($form);
        $this->dependencies['acl']->method('hasRole')->willReturnCallback(static fn ($role): bool => 'site_editor' === $role);
        $this->dependencies['reaSite']->method('exists')->willReturnCallback(static fn (int $id): bool => 4 === $id);
        $this->dependencies['curriculumTerms']->method('schemeId')->willReturn(100);
        $this->siteCounts = static fn (string $resource, array $query): int => match (true) {
            'item_sets' === $resource => 1,
            isset($query['site_id']) => 8,
            default => 10,
        };
        $settings = $this->dependencies['settings'];
        $messages = fn (): array => array_map('strval', $this->messages->messages);

        $this->request->post = false;
        $this->controller->configAction();
        $this->assertContains(\OERManager\Service\Curriculum\CurriculumSite::NO_SITE, $messages());

        $this->request->post = true;
        $this->params->post = [$site => '99'];
        $this->controller->configAction();
        $this->assertNull($settings->get($site));
        $this->assertContains('El sitio 99 no existe: no se guarda como sitio Currículo.', $messages());

        $this->params->post = [$site => '4'];
        $this->controller->configAction();
        $this->assertSame(4, $settings->get($site));

        $this->request->post = false;
        $this->controller->configAction();
        $this->assertContains('Hay 2 de 10 términos del currículo fuera del sitio Currículo (4): los curadores y '
            . 'proponentes no los verán. Los asigna la sincronización de EducationalCurriculum.', $messages());
    }

    public function testConfigValidatesOrDetectsTheCurriculumItemSet(): void
    {
        $form = $this->getMockBuilder(\OERManager\Form\ConfigForm::class)->onlyMethods(['isValid'])->getMock();
        $form->init();
        $form->method('isValid')->willReturn(true);
        $this->dependencies['formElementManager']->method('get')->willReturn($form);
        $terms = $this->dependencies['curriculumTerms'];
        $terms->method('isScheme')->willReturnCallback(static fn (int $id): bool => 46259 === $id);
        $terms->method('detectSchemeId')->willReturn(46259);
        $settings = $this->dependencies['settings'];
        $this->request->post = true;

        $settings->set(CurriculumTerms::SCHEME_SETTING, 46259);
        $this->params->post = [CurriculumTerms::SCHEME_SETTING => '7'];
        $this->controller->configAction();
        $this->assertSame(46259, $settings->get(CurriculumTerms::SCHEME_SETTING));
        $this->assertContains(
            'El conjunto 7 no es el currículo: su dcterms:identifier no acaba en id/curriculo.',
            array_map('strval', $this->messages->messages)
        );

        $this->params->post = [CurriculumTerms::SCHEME_SETTING => ''];
        $this->controller->configAction();
        $this->assertSame(46259, $settings->get(CurriculumTerms::SCHEME_SETTING));

        $settings->set(CurriculumTerms::SCHEME_SETTING, null);
        $this->params->post = [CurriculumTerms::SCHEME_SETTING => '46259'];
        $this->controller->configAction();
        $this->assertSame(46259, $settings->get(CurriculumTerms::SCHEME_SETTING));
    }

    /** TASK-099: only the owner gets their actions in the drawer, those the state allows. */
    public function testTheDrawerGivesTheOwnerTheirOwnActions(): void
    {
        $this->params->query = ['id' => 7];
        $this->dependencies['itemPanelData']->method('forItem')->willReturn([]);
        $this->dependencies['acl']->method('userIsAllowed')->willReturn(true);
        $this->controller->plugins['identity'] = $this->user(9, 'rea_curador');
        $this->assertNull($this->controller->drawerDetailsAction()->getVariable('owner'));

        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = new class {
            public function id()
            {
                return 3;
            }
        };
        $this->workflowStatus = WorkflowStatus::REJECTED;
        $owner = $this->controller->drawerDetailsAction()->getVariable('owner');
        $this->assertTrue($owner['isProposer']);
        $this->assertTrue($owner['canPropose']);
        $this->assertFalse($owner['canWithdraw']);
        $this->assertStringEndsWith('?id=7', $owner['continueUrl']);
        $this->assertSame('<p>Declaro que tengo los derechos.</p>', $owner['declaration']['html']);

        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $owner = $this->controller->drawerDetailsAction()->getVariable('owner');
        $this->assertFalse($owner['canPropose']);
        $this->assertTrue($owner['canWithdraw']);
        $this->assertNull($owner['continueUrl']);

        // Published, but on no public site: there is no page to visit.
        $this->workflowStatus = WorkflowStatus::PUBLISHED;
        $this->isPublic = true;
        $owner = $this->controller->drawerDetailsAction()->getVariable('owner');
        $this->assertFalse($owner['canPropose'] || $owner['canWithdraw']);
        $this->assertNull($owner['siteUrl']);
    }

    public function testDrawerDetailsHandlesUnavailableAndReadableItems(): void
    {
        $this->assertNull($this->controller->drawerDetailsAction()->getVariable('panel'));
        $this->params->query = ['id' => 7];
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->dependencies['itemPanelData']->method('forItem')->willReturn([]);
        $this->dependencies['acl']->method('userIsAllowed')->willReturn(true);
        $view = $this->controller->drawerDetailsAction();
        $this->assertSame('ok', $view->getVariable('rail'));
        $this->assertTrue($view->getVariable('canPublish'));
        $this->assertTrue($view->getVariable('canReject'));
        $this->assertTrue($view->getVariable('canDiscard'));
        $this->assertFalse($view->getVariable('canUnpublish'));
        $this->assertFalse($view->getVariable('canReopen'));
        $this->assertSame('admin/oer-manager/discard', $view->getVariable('discardUrl'));
    }

    /** TASK-106: only who may publish is told, and a failed search does not break the drawer. */
    public function testWhoMayPublishIsToldOfPossibleDuplicates(): void
    {
        $this->params->query = ['id' => 7];
        $this->dependencies['itemPanelData']->method('forItem')->willReturn([]);
        $this->dependencies['acl']->method('userIsAllowed')->willReturn(true);
        $twin = [['id' => 9, 'title' => 'Fracciones', 'reason' => 'title']];
        $calls = 0;
        $this->dependencies['duplicateFinder']->method('find')->willReturnCallback(
            function (string $title, string $name, ?int $except) use ($twin, &$calls): array {
                $this->assertSame(7, $except);
                if (++$calls > 1) {
                    throw new \RuntimeException('database gone');
                }
                return $twin;
            }
        );

        $this->workflowStatus = WorkflowStatus::DISCARDED;
        $this->assertSame([], $this->controller->drawerDetailsAction()->getVariable('duplicates'));
        $this->assertSame(0, $calls);
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertSame($twin, $this->controller->drawerDetailsAction()->getVariable('duplicates'));
        $this->assertSame([], $this->controller->drawerDetailsAction()->getVariable('duplicates'));
    }

    /**
     * TASK-067: each workflow button needs its own privilege, so a proposer
     * (who inherits view-all from site_editor) never sees a curator's button.
     */
    public function testDrawerWorkflowButtonsFollowEachPrivilege(): void
    {
        $this->params->query = ['id' => 7];
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->dependencies['itemPanelData']->method('forItem')->willReturn([]);
        $this->dependencies['acl']->method('userIsAllowed')
            ->willReturnCallback(static fn ($resource, $privilege) => 'reject-proposal' === $privilege);
        $view = $this->controller->drawerDetailsAction();
        $this->assertTrue($view->getVariable('canReject'));
        $this->assertFalse($view->getVariable('canPublish'));
        $this->assertFalse($view->getVariable('canDiscard'));
    }

    /**
     * «Confirmar y publicar» (ADR-0023 §3): the panel's pending re-cataloguing
     * is applied first; if that write fails nothing is published.
     */
    public function testConfirmAndPublishAppliesTheRecataloguingFirst(): void
    {
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador', 'Curadora');
        $this->params->post['alignment'] = ['lrmi:teaches' => [11]];
        $recatalog = $this->dependencies['recatalogService'];
        $recatalog->expects($this->exactly(2))->method('apply')
            ->with(7, ['lrmi:teaches' => [11]], 'Curadora', [])
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new \RuntimeException('invalid_targets')),
                ['updated' => true, 'properties' => ['lrmi:teaches']]
            );
        $failed = $this->controller->publishProposalAction();
        $this->assertFalse($failed->getVariable('updated'));
        $this->assertSame('invalid_targets', $failed->getVariable('error'));
        $this->assertSame(0, $this->updates, 'a failed re-cataloguing publishes nothing');

        // The gate ignores «Publicado fuera del flujo» (publishing is what regularises
        // it) and, since ADR-0028, missing anchoring and other metadata warnings.
        $this->issues = [
            ['severity' => 'warning', 'code' => 'published_out_of_flow', 'field' => 'o:is_public',
                'message' => 'Out of flow'],
            ['severity' => 'warning', 'code' => 'missing_alignment', 'field' => 'lrmi:teaches',
                'message' => 'No anchoring'],
            ['severity' => 'error', 'code' => 'dead_link', 'field' => 'schema:about', 'message' => 'Dead link'],
        ];
        $done = $this->controller->publishProposalAction();
        $this->assertTrue($done->getVariable('updated'));
        $this->assertSame('Publicado', $done->getVariable('status'));
        $this->assertSame(1, $this->updates);
    }

    public function testPublicationRequiresIntegrityAndValidWorkflowTransition(): void
    {
        // ADR-0028: a blocking code (here, no licence) stops the publication.
        $this->issues = [[
            'severity' => 'warning', 'code' => 'missing_license', 'field' => 'dcterms:license',
            'message' => 'Title missing',
        ]];
        foreach ([true, false] as $ajax) {
            $this->request->ajax = $ajax;
            $result = $this->controller->publishProposalAction();
            if ($ajax) {
                $this->assertSame($this->issues, $result->getVariable('issues'));
            } else {
                $this->assertSame('admin/id', $result[0]);
                $this->assertStringContainsString('Title missing', end($this->messages->messages));
            }
        }
        $this->issues = [];
        foreach (
            [
            'propose' => WorkflowStatus::PROPOSED, 'rejectProposal' => '', 'publishProposal' => '',
            ] as $action => $status
        ) {
            $this->workflowStatus = $status;
            $this->assertSame('admin/id', $this->controller->{$action . 'Action'}()[0]);
        }
    }

    public function testLastEventFailureReturnsNoEventAndDispatchFailureIsSanitized(): void
    {
        $this->dependencies['recatalogService']->method('lastEvent')
            ->willThrowException(new \RuntimeException('private'));
        $this->assertNull($this->data('recatalogLastEvent')['event']);
        $this->dependencies['settings']->set(LlmSettings::ENABLED, true);
        $this->dependencies['settings']->set(LlmSettings::MODEL, 'model');
        $this->dependencies['jobDispatcher']->method('dispatch')->willThrowException(new \RuntimeException('private'));
        $this->assertSame('dispatch', $this->data('aiPropose')['error']);
    }

    /**
     * TASK-035 §2 (owner decision 2026-11-18): every curricular entry of the
     * panel applies RecatalogRule before any work, and refuses with a code and
     * a message the panel shows.
     */
    public function testRecatalogEntriesRefuseWhatTheRuleRefuses(): void
    {
        $recatalog = $this->dependencies['recatalogService'];
        foreach (['preview', 'apply', 'undo', 'lastEvent'] as $method) {
            $recatalog->expects($this->never())->method($method);
        }
        $this->params->post['alignment'] = ['lrmi:teaches' => [1]];
        $cases = [
            'no identity' => [null, '', RecatalogRule::ROLE],
            'a site administrator' => [$this->user(5, 'site_admin'), '', RecatalogRule::ROLE],
            'curator on Descartado' => [$this->user(1, 'rea_curador'), WorkflowStatus::DISCARDED, RecatalogRule::DISCARDED],
            'admin on Descartado' => [$this->user(1, 'global_admin'), WorkflowStatus::DISCARDED, RecatalogRule::DISCARDED],
            'proposer on Propuesto' => [$this->user(3, 'rea_proponente'), WorkflowStatus::PROPOSED, RecatalogRule::STATUS],
            'proposer on Publicado' => [$this->user(3, 'rea_proponente'), WorkflowStatus::PUBLISHED, RecatalogRule::STATUS],
        ];
        $this->owner = $this->ownedBy(3);
        foreach ($cases as $case => [$identity, $status, $code]) {
            $this->controller->plugins['identity'] = $identity;
            $this->workflowStatus = $status;
            foreach (['recatalogPreview', 'recatalogApply', 'recatalogUndo'] as $action) {
                $data = $this->data($action);
                $this->assertFalse($data['updated'], $case . ' ' . $action);
                $this->assertSame($code, $data['error'], $case . ' ' . $action);
                $this->assertSame(RecatalogRule::message($code), $data['message'], $case . ' ' . $action);
            }
            $this->assertNull($this->data('recatalogLastEvent')['event'], $case);
        }

        // Without native update (IsolatedSites, a foreign site), not even a curator.
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $this->workflowStatus = '';
        $this->canUpdate = false;
        $this->assertSame(RecatalogRule::NO_UPDATE, $this->data('recatalogApply')['error']);
        $this->canUpdate = true;

        // A proposer on someone else's REA gets the same answer as for a
        // missing one (security review: existence is not revealed).
        $this->controller->plugins['identity'] = $this->user(4, 'rea_proponente');
        foreach (['recatalogPreview', 'recatalogApply', 'recatalogUndo'] as $action) {
            $this->assertSame('not_found', $this->data($action)['error'], $action);
            $this->assertSame(IndexController::NOT_FOUND_MESSAGE, $this->data($action)['message'], $action);
        }
        $this->assertNull($this->data('recatalogLastEvent')['event']);

        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $this->missingItem = true;
        foreach (['recatalogPreview', 'recatalogApply', 'recatalogUndo'] as $action) {
            $this->assertSame('not_found', $this->data($action)['error'], $action);
        }
    }

    /** The owner's table, allowed side: who reaches the service and in which state. */
    public function testRecatalogReachesTheServiceWhenTheRuleAllows(): void
    {
        $recatalog = $this->dependencies['recatalogService'];
        $recatalog->method('preview')->willReturn(['diff']);
        $recatalog->method('apply')->willReturn(['updated' => true]);
        $recatalog->method('lastEvent')->willReturn(self::CURRICULUM_EVENT);
        $recatalog->method('undo')->willReturn(['updated' => true]);
        $this->params->post['alignment'] = ['lrmi:teaches' => [1]];
        $this->owner = $this->ownedBy(3);
        $cases = [
            'proposer, own Borrador' => [$this->user(3, 'rea_proponente'), '', false],
            'proposer, own Rechazado' => [$this->user(3, 'rea_proponente'), WorkflowStatus::REJECTED, false],
            'curator, Propuesto' => [$this->user(1, 'rea_curador'), WorkflowStatus::PROPOSED, false],
            'curator, Publicado' => [$this->user(1, 'rea_curador'), WorkflowStatus::PUBLISHED, true],
            'curator, out of flow' => [$this->user(1, 'rea_curador'), '', true],
            'admin, private Borrador' => [$this->user(1, 'global_admin'), '', false],
        ];
        foreach ($cases as $case => [$identity, $status, $isPublic]) {
            $this->controller->plugins['identity'] = $identity;
            $this->workflowStatus = $status;
            $this->isPublic = $isPublic;
            $this->assertSame(['diff'], $this->data('recatalogPreview')['diff'], $case);
            $this->assertTrue($this->data('recatalogApply')['updated'], $case);
            $this->assertTrue($this->data('recatalogUndo')['updated'], $case);
            $this->assertSame('Curator', $this->data('recatalogLastEvent')['event']['contributor'], $case);
        }
    }

    /**
     * The ledger mixes curricular and governance events: a proposer may undo
     * the former on their REA, never a licence or authorship change.
     */
    public function testUndoingAGovernanceEventNeedsTheGovernancePrivilege(): void
    {
        $event = self::CURRICULUM_EVENT;
        $event['payload'] = ['v' => 1, 'op' => 'recatalog', 'undoOf' => null, 'terms' => ['dcterms:license' => []]];
        $this->dependencies['recatalogService']->method('lastEvent')->willReturn($event);
        $this->dependencies['governanceService']->method('undoEvent')->willReturn(['updated' => true]);
        $this->owner = $this->ownedBy(3);
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $allowGovernance = false;
        $this->dependencies['acl']->method('userIsAllowed')
            ->willReturnCallback(static function ($resource, $privilege) use (&$allowGovernance) {
                return 'governance-apply' === $privilege ? $allowGovernance : true;
            });

        $data = $this->data('recatalogUndo');
        $this->assertSame('governance_undo', $data['error']);
        $this->assertNotSame('', $data['message']);
        // The panel is not told of an event it could not undo.
        $this->assertNull($this->data('recatalogLastEvent')['event']);

        $allowGovernance = true;
        $this->assertSame('Curator', $this->data('recatalogLastEvent')['event']['contributor']);
        $this->assertTrue($this->data('recatalogUndo')['updated']);
    }

    /** «Confirmar y publicar» writes a pending re-cataloguing only if the rule allows it. */
    public function testConfirmAndPublishChecksTheRuleBeforeWritingTheAlignment(): void
    {
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->params->post['alignment'] = ['lrmi:teaches' => [11]];
        $this->dependencies['recatalogService']->expects($this->never())->method('apply');
        $this->owner = $this->ownedBy(3);
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $result = $this->controller->publishProposalAction();
        $this->assertSame(RecatalogRule::STATUS, $result->getVariable('error'));
        $this->assertSame(0, $this->updates);
    }

    /**
     * TASK-035 §1: the panel brings its own pre-fill (no `/api`), and whether
     * to offer the editor is the rule's answer for this user and this item.
     */
    public function testDrawerDetailsCarriesThePrefillAndTheRuleDecision(): void
    {
        $current = ['lrmi:teaches' => [['id' => 11, 'title' => 'Saber']]];
        $this->dependencies['itemPanelData']->method('forItem')->willReturn(['current' => $current]);
        $allowed = true;
        $this->dependencies['acl']->method('userIsAllowed')
            ->willReturnCallback(static function ($resource, $privilege) use (&$allowed) {
                return 'recatalog-apply' === $privilege ? $allowed : false;
            });
        $this->params->query = ['id' => 7];
        $this->owner = $this->ownedBy(3);

        // Unreadable item: nothing to offer.
        $this->missingItem = true;
        $this->assertSame(
            ['allowed' => false, 'reason' => '', 'current' => [], 'aiProposal' => null],
            $this->controller->drawerDetailsAction()->getVariable('recatalog')
        );
        $this->missingItem = false;

        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->assertSame(
            ['allowed' => true, 'reason' => '', 'current' => $current, 'aiProposal' => null],
            $this->controller->drawerDetailsAction()->getVariable('recatalog')
        );

        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertSame(
            [
                'allowed' => false,
                'reason' => RecatalogRule::message(RecatalogRule::STATUS),
                'current' => $current,
                'aiProposal' => null,
            ],
            $this->controller->drawerDetailsAction()->getVariable('recatalog')
        );

        // Without the privilege at all the panel says nothing about re-cataloguing.
        $allowed = false;
        $this->assertSame(
            ['allowed' => false, 'reason' => '', 'current' => $current, 'aiProposal' => null],
            $this->controller->drawerDetailsAction()->getVariable('recatalog')
        );
    }

    /**
     * Security review of TASK-035: a proposer reads the panel and the curation
     * history only of their own REA; for any other the answer is the same as
     * for an unreadable item (existence is not revealed).
     */
    public function testAProposerReadsThePanelAndHistoryOnlyOfTheirOwnReas(): void
    {
        $this->dependencies['itemPanelData']->method('forItem')->willReturn(['current' => []]);
        $this->dependencies['recatalogService']->method('history')->willReturn([['summary' => 'Rejected by X']]);
        $this->params->query = ['id' => 7];
        $this->owner = $this->ownedBy(3);

        foreach ([false, true] as $isPublic) {
            $this->isPublic = $isPublic;
            $this->controller->plugins['identity'] = $this->user(4, 'rea_proponente');
            $this->assertNull($this->controller->drawerDetailsAction()->getVariable('panel'));
            $this->assertNull($this->data('drawerHistory')['history']);

            $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
            $this->assertNotNull($this->controller->drawerDetailsAction()->getVariable('panel'));
            $this->assertSame([['summary' => 'Rejected by X']], $this->data('drawerHistory')['history']);

            foreach (['rea_curador', 'global_admin'] as $role) {
                $this->controller->plugins['identity'] = $this->user(9, $role);
                $this->assertNotNull($this->controller->drawerDetailsAction()->getVariable('panel'), $role);
                $this->assertNotNull($this->data('drawerHistory')['history'], $role);
            }
        }
        // An item without owner is nobody's own.
        $this->owner = null;
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->assertNull($this->data('drawerHistory')['history']);
    }

    /** TASK-070: ids from the resolver bound the page search. */
    public function testConstrainedIdsBoundThePageSearch(): void
    {
        $this->dependencies['idConstraintResolver']->method('resolve')->willReturn([7, 9]);

        $view = $this->controller->indexAction();

        $this->assertSame([$this->item], $view->getVariable('items'));
        $this->assertSame([7, 9], end($this->searches)['id']);
    }

    /** TASK-070: the core ignores `id => []` and would list every REA. */
    public function testAnEmptyIdSetShowsNoResultsWithoutSearching(): void
    {
        $this->dependencies['idConstraintResolver']->method('resolve')->willReturn([]);

        $view = $this->controller->indexAction();

        $this->assertSame([], $view->getVariable('items'));
        $this->assertSame(0, $view->getVariable('totalResults'));
        $this->assertSame([], $this->searches);
    }

    public function testTheSearchFormKnowsWhetherRequiredFieldsExist(): void
    {
        $this->dependencies['idConstraintResolver']->method('hasRequiredFields')->willReturn(true);

        $this->assertTrue($this->controller->searchAction()->getVariable('requiredFieldsAvailable'));
    }

    /** TASK-096: short lists are native drop-downs; the licence is chosen, not typed. */
    public function testTheSearchFormOffersCoursesAxesAndLicences(): void
    {
        $row = static fn (int $id, string $title, string $parent): array => [
            'id' => $id, 'title' => $title, 'parentTitle' => $parent,
        ];
        $this->dependencies['curriculumSearch']->method('searchDimension')->willReturn([
            $row(4, '1º Primaria', 'Educación Primaria'), $row(5, '1º ESO', 'ESO'), $row(6, '2º ESO', 'ESO'),
        ]);
        $this->dependencies['curriculumSearch']->method('searchAxes')->willReturn([$row(8, 'Familias', '')]);
        $this->licenceEntries = [['uri' => 'http://by', 'label' => 'CC BY'], ['uri' => 'http://bare']];
        $view = $this->controller->searchAction();
        $this->assertSame(
            ['Educación Primaria' => [4 => '1º Primaria'], 'ESO' => [5 => '1º ESO', 6 => '2º ESO']],
            $view->getVariable('courses')
        );
        $this->assertSame([8 => 'Familias'], $view->getVariable('axes'));
        $this->assertSame(['http://by' => 'CC BY', 'http://bare' => 'http://bare'], $view->getVariable('licences'));
    }

    /**
     * TASK-070 review: The count of a queue drops only when the REA was in it and
     * is no longer in it; the action name alone does not say so.
     */
    public function testWorkflowJsonSaysWhetherTheReaLeftTheQueue(): void
    {
        $this->request->ajax = true;
        $this->applyWrites = true;
        $cases = [
            'private Propuesto rejected' => ['rejectProposal', WorkflowStatus::PROPOSED, false, 'proposed'],
            'public Propuesto rejected moves to the other queue' => ['rejectProposal', WorkflowStatus::PROPOSED, true, 'proposed'],
            'private Rechazado discarded was never queued' => ['discard', WorkflowStatus::REJECTED, false, null],
            'public outside the flow discarded' => ['discard', '', true, 'out_of_flow'],
        ];
        foreach ($cases as $case => [$action, $status, $isPublic, $left]) {
            $this->workflowStatus = $status;
            $this->isPublic = $isPublic;
            $data = $this->data($action);
            $this->assertTrue($data['updated'], $case);
            $this->assertSame($left, $data['leftQueue'] ?? null, $case);
        }
    }

    /** TASK-070 code review: `title[]=x` used to reach `$escape()` in the views and fail with HTTP 500. */
    public function testArrayValuedFiltersNeverReachTheSearchOrTheViews(): void
    {
        $this->params->query = ['title' => ['x'], 'status' => ['queue'], 'missing' => ['licence']];

        $this->assertSame(['missing' => ['licence']], $this->controller->indexAction()->getVariable('query'));
        $this->assertSame(['missing' => ['licence']], $this->controller->searchAction()->getVariable('query'));
    }

    /**
     * TASK-070 code review: «Reabrir» and «Despublicar» bring a REA back into
     * the queue, so its count must be able to go up as well as down.
     */
    public function testWorkflowJsonSaysWhetherTheReaEnteredTheQueue(): void
    {
        $this->request->ajax = true;
        $this->applyWrites = true;
        $cases = [
            'private Descartado reopened' => ['reopen', WorkflowStatus::DISCARDED, false, 'proposed', null],
            'public Publicado unpublished' => ['unpublish', WorkflowStatus::PUBLISHED, true, 'proposed', null],
            'private Propuesto rejected' => ['rejectProposal', WorkflowStatus::PROPOSED, false, null, 'proposed'],
        ];
        foreach ($cases as $case => [$action, $status, $isPublic, $entered, $left]) {
            $this->workflowStatus = $status;
            $this->isPublic = $isPublic;
            $data = $this->data($action);
            $this->assertTrue($data['updated'], $case);
            $this->assertSame($entered, $data['enteredQueue'] ?? null, $case);
            $this->assertSame($left, $data['leftQueue'] ?? null, $case);
        }
    }

    private function storedProposalText(): string
    {
        return \OERManager\Service\Ai\StoredProposal::encode([
            'created' => '2026-11-25T10:31:07+00:00', 'model' => 'm', 'item_modified' => null,
            'alignment' => ['lrmi:teaches' => [7]], 'justifications' => [],
        ]);
    }

    /** TASK-011: the stored proposal reaches the panel only for who may propose with AI. */
    public function testTheStoredProposalReachesOnlyUsersAllowedToProposeWithAi(): void
    {
        $this->dependencies['itemPanelData']->method('forItem')->willReturn(['current' => []]);
        $aiAllowed = true;
        $this->dependencies['acl']->method('userIsAllowed')
            ->willReturnCallback(static function ($resource, $privilege) use (&$aiAllowed) {
                return 'ai-propose' === $privilege ? $aiAllowed : 'recatalog-apply' === $privilege;
            });
        $this->params->query = ['id' => 7];
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $this->dataValues = ['Otro uso', $this->storedProposalText()];

        $proposal = $this->controller->drawerDetailsAction()->getVariable('recatalog')['aiProposal'];
        $this->assertSame('2026-11-25T10:31:07+00:00', $proposal['created']);
        $this->assertSame(['lrmi:teaches' => [['id' => 7, 'title' => 'Course']]], $proposal['alignment']);

        $aiAllowed = false;
        $this->assertNull($this->controller->drawerDetailsAction()->getVariable('recatalog')['aiProposal']);
    }

    public function testDiscardingTheProposalRemovesIt(): void
    {
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador');
        $this->params->post = ['id' => 7, 'csrf' => 'valid'];
        $this->dependencies['storedProposals']->expects($this->once())->method('remove')->with(7)->willReturn(true);
        $this->assertSame(['removed' => true], $this->data('aiProposalDiscard'));
    }

    public function testDiscardingTheProposalIsPostCsrfAndRuleGuarded(): void
    {
        $this->dependencies['storedProposals']->expects($this->never())->method('remove');
        $this->request->post = false;
        $this->assertSame('method', $this->data('aiProposalDiscard')['error']);
        $this->request->post = true;
        $this->params->post = ['id' => 7, 'csrf' => 'bad'];
        $this->assertSame('csrf', $this->data('aiProposalDiscard')['error']);
        // A proposer on a REA in the queue: the re-cataloguing rule refuses.
        $this->params->post = ['id' => 7, 'csrf' => 'valid'];
        $this->controller->plugins['identity'] = $this->user(3, 'rea_proponente');
        $this->owner = $this->ownedBy(3);
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertSame('denied', $this->data('aiProposalDiscard')['error']);
    }

    public function testApplyPublishAndDiscardRemoveTheProposalButRejectKeepsIt(): void
    {
        $removed = [];
        $this->dependencies['storedProposals']->method('remove')
            ->willReturnCallback(static function (int $id) use (&$removed): bool {
                $removed[] = $id;
                return true;
            });
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador', 'Curadora');
        $this->request->ajax = true;
        $this->dependencies['recatalogService']->method('apply')->willReturn(['updated' => true]);

        $this->params->post = ['id' => 7, 'csrf' => 'valid', 'alignment' => ['lrmi:teaches' => [11]]];
        $this->assertTrue($this->data('recatalogApply')['updated']);
        $this->assertSame([7], $removed);

        $this->params->post = ['id' => 7, 'csrf' => 'valid'];
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertTrue($this->data('publishProposal')['updated']);
        $this->assertSame([7, 7], $removed);

        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->params->post = ['id' => 7, 'csrf' => 'valid', 'reason' => 'Revise',
                'declaration' => '437c73d697f2'];
        $this->assertTrue($this->data('rejectProposal')['updated']);
        $this->assertSame([7, 7], $removed, 'a rejection keeps the proposal');

        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertTrue($this->data('discard')['updated']);
        $this->assertSame([7, 7, 7], $removed);
    }

    public function testARemovalFailureNeverBreaksTheAction(): void
    {
        $this->dependencies['storedProposals']->method('remove')->willThrowException(new \RuntimeException('db'));
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador', 'Curadora');
        $this->request->ajax = true;
        $this->params->post = ['id' => 7, 'csrf' => 'valid'];
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->assertTrue($this->data('publishProposal')['updated']);
    }

    /** Final review of TASK-011: the re-cataloguing written by «Confirmar y publicar» drops the proposal even if the gate refuses. */
    public function testConfirmAndPublishDropsTheProposalOnceItsReCataloguingIsWritten(): void
    {
        $removed = 0;
        $this->dependencies['storedProposals']->method('remove')
            ->willReturnCallback(static function () use (&$removed): bool {
                $removed++;
                return true;
            });
        $this->controller->plugins['identity'] = $this->user(1, 'rea_curador', 'Curadora');
        $this->request->ajax = true;
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->params->post = ['id' => 7, 'csrf' => 'valid', 'alignment' => ['lrmi:teaches' => [11]]];
        $this->dependencies['recatalogService']->method('apply')->willReturn(['updated' => true]);
        $this->issues = [['severity' => 'error', 'code' => 'missing_license', 'field' => 'dcterms:license',
            'message' => 'Sin licencia']];
        $this->assertSame('integrity', $this->data('publishProposal')['error']);
        $this->assertSame(1, $removed);
    }

    /** TASK-110: told once the transition is stored, and only then. */
    public function testOnlyAStoredTransitionIsNotified(): void
    {
        $told = [];
        $this->dependencies['notifier']->method('notify')
            ->willReturnCallback(function (string $action, int $id) use (&$told): void {
                $told[] = [$action, $id];
            });
        $this->workflowStatus = WorkflowStatus::DISCARDED;
        $this->controller->rejectProposalAction();
        $this->assertSame([], $told);
        $this->workflowStatus = WorkflowStatus::PROPOSED;
        $this->controller->rejectProposalAction();
        $this->assertSame([['reject', 7]], $told);
    }
}
