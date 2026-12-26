<?php

namespace OERManager\Controller\Admin;

use Laminas\Form\FormElementManager;
use Laminas\Log\LoggerInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Session\Container as SessionContainer;
use Laminas\Validator\Csrf;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use OERManager\Form\ConfigForm;
use OERManager\Service\Ai\ProposalStore;
use OERManager\Service\Ai\StoredProposal;
use OERManager\Service\Ai\StoredProposals;
use OERManager\Service\ComputedFilter;
use OERManager\Service\ComputedPredicates;
use OERManager\Service\ConfigChoices;
use OERManager\Service\ConfigPayload;
use OERManager\Service\CurationEvent;
use OERManager\Service\Curation\MissingRequiredFieldsException;
use OERManager\Service\Curation\UndoRouter;
use OERManager\Service\Governance\BatchJobLookup;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\Governance\GovernanceFields;
use OERManager\Service\Governance\IntegrityPolicy;
use OERManager\Service\Governance\CurationHistory;
use OERManager\Service\GovernanceService;
use OERManager\Service\IdConstraintResolver;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\ItemPanelData;
use OERManager\Service\Llm\LlmSettings;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\PanelAreas;
use OERManager\Service\ReaSite;
use OERManager\Service\RecatalogService;
use OERManager\Service\ResourceTypeVocab;
use OERManager\Service\Wizard\ResourceTypeExtensions;
use OERManager\Service\Wizard\DuplicateFinder;
use OERManager\Service\Usage\UsageCounter;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\PublicationRecord;
use OERManager\Service\Workflow\ReasonVocabularies;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\RecatalogRule;
use OERManager\Service\Workflow\DeclarationHtml;
use OERManager\Service\Workflow\ResponsibleDeclaration;
use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowNotifier;
use OERManager\Service\Workflow\WorkflowReason;
use OERManager\Service\Workflow\WorkflowService;
use OERManager\Service\Workflow\WorkflowStatus;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Exception\ValidationException;
use Omeka\Job\Dispatcher;
use Omeka\Permissions\Acl;
use Omeka\Permissions\Exception\PermissionDeniedException;
use Omeka\Settings\Settings;
use Omeka\Stdlib\Message;

/**
 * Vista maestra del catálogo REA (TASK-003, ADR-0005) y re-catalogador
 * curricular/tags (TASK-004, RF-004/RF-005). El re-catalogador sigue el patrón
 * obligatorio preview + confirmación + auditoría (skill recatalogador).
 */
class IndexController extends AbstractActionController
{
    /** Identificadores del token CSRF de la escritura del re-catalogador. */
    public const CSRF_NAME = 'oer_recatalog';
    public const CSRF_SALT = 'oermanager';

    /** Course subjects per tree request (a REA rarely has more than a few). */
    private const MAX_TREE_SUBJECTS = 10;

    /**
     * «Explorar cursos» / «Ver materias» (TASK-065 B8 addendum): the children
     * of ONE parent, listed whole. A course has ≤ a few dozen subjects.
     */
    private const BROWSE_LIMIT = 100;

    /** Courses and axes offered whole in the advanced search (TASK-096); both sets are small and closed. */
    private const SEARCH_LIST_LIMIT = 200;

    /** Linked knowledge/criteria ids checked for retirement per request. */
    private const MAX_TREE_LINKED = 500;

    /** What the configuration page says of an id ConfigPayload::checkTargets() rejected, by setting. */
    private const REJECTED_TARGET = [
        CurriculumTerms::SCHEME_SETTING =>
            'El conjunto %d no es el currículo: su dcterms:identifier no acaba en id/curriculo.', // @translate
        ReaSite::SETTING => 'El sitio %d no existe: no se guarda como sitio REA.', // @translate
        CurriculumSite::SETTING => 'El sitio %d no existe: no se guarda como sitio Currículo.', // @translate
    ];

    private MasterViewQuery $masterViewQuery;
    private CurriculumSearch $curriculumSearch;
    private RecatalogService $recatalogService;
    private LoggerInterface $logger;
    private Settings $settings;
    private Dispatcher $jobDispatcher;
    private ProposalStore $proposalStore;
    private ComputedFilter $computedFilter;
    private ResourceTypeVocab $resourceTypeVocab;
    private FormElementManager $formElementManager;
    private IntegrityChecker $integrityChecker;
    private ItemPanelData $itemPanelData;
    private WorkflowService $workflowService;
    private Acl $acl;
    private GovernanceService $governanceService;
    private UndoRouter $undoRouter;
    private BatchJobLookup $jobLookup;
    private CurriculumTerms $curriculumTerms;
    private ReaSite $reaSite;
    private ReaStateReader $reaStateReader;
    private ReasonVocabularies $reasonVocabularies;
    private IdConstraintResolver $idConstraintResolver;
    private StoredProposals $storedProposals;

    public function __construct(
        MasterViewQuery $masterViewQuery,
        CurriculumSearch $curriculumSearch,
        RecatalogService $recatalogService,
        LoggerInterface $logger,
        Settings $settings,
        Dispatcher $jobDispatcher,
        ProposalStore $proposalStore,
        ComputedFilter $computedFilter,
        ResourceTypeVocab $resourceTypeVocab,
        FormElementManager $formElementManager,
        IntegrityChecker $integrityChecker,
        ItemPanelData $itemPanelData,
        WorkflowService $workflowService,
        Acl $acl,
        GovernanceService $governanceService,
        UndoRouter $undoRouter,
        BatchJobLookup $jobLookup,
        CurriculumTerms $curriculumTerms,
        ReaSite $reaSite,
        ReasonVocabularies $reasonVocabularies,
        IdConstraintResolver $idConstraintResolver,
        StoredProposals $storedProposals,
        ReaStateReader $reaStateReader,
        // TASK-069 (c): warnings about the «Currículo» site on the configuration page.
        private readonly ?CurriculumSite $curriculumSite = null,
        // TASK-092: the names the drop-downs of the configuration page offer.
        private readonly ?ConfigChoices $configChoices = null,
        // TASK-106: the wizard's duplicate warning, also for whoever publishes.
        private readonly ?DuplicateFinder $duplicateFinder = null,
        // TASK-110: e-mail notices of the workflow.
        private readonly ?WorkflowNotifier $notifier = null,
        // TASK-113: how much each REA of the owner is used.
        private readonly ?UsageCounter $usageCounter = null
    ) {
        $this->masterViewQuery = $masterViewQuery;
        $this->curriculumSearch = $curriculumSearch;
        $this->recatalogService = $recatalogService;
        $this->logger = $logger;
        $this->settings = $settings;
        $this->jobDispatcher = $jobDispatcher;
        $this->proposalStore = $proposalStore;
        $this->computedFilter = $computedFilter;
        $this->resourceTypeVocab = $resourceTypeVocab;
        $this->formElementManager = $formElementManager;
        $this->integrityChecker = $integrityChecker;
        $this->itemPanelData = $itemPanelData;
        $this->workflowService = $workflowService;
        $this->acl = $acl;
        $this->governanceService = $governanceService;
        $this->undoRouter = $undoRouter;
        $this->jobLookup = $jobLookup;
        $this->curriculumTerms = $curriculumTerms;
        $this->reaSite = $reaSite;
        $this->reasonVocabularies = $reasonVocabularies;
        $this->idConstraintResolver = $idConstraintResolver;
        $this->storedProposals = $storedProposals;
        $this->reaStateReader = $reaStateReader;
    }

    /** Validador CSRF compartido por la vista (genera) y el apply (valida). */
    private function csrfValidator(): Csrf
    {
        return new Csrf([
            'name' => self::CSRF_NAME,
            'salt' => self::CSRF_SALT,
            'timeout' => 3600,
        ]);
    }

    public function indexAction()
    {
        // Orden por defecto de `oer_items` (TASK-028, D5): escribe sort_by y
        // sort_order en la request si no vienen, así que ha de ir ANTES de leer
        // la query. Es el patrón del core (cfr. Admin\ItemController::browseAction).
        $this->browse()->setDefaults('oer_items');
        $query = MasterViewQuery::normalizeQuery($this->params()->fromQuery());
        $searchParams = $this->masterViewQuery->buildSearchParams($query);

        // TASK-070: «En cola» and «Sin campo obligatorio» are unions the core
        // cannot search in one query; the resolver turns them into ids.
        $constrainedIds = $this->idConstraintResolver->resolve($query);
        if (null !== $constrainedIds) {
            $searchParams['id'] = $constrainedIds;
        }

        // Una sola rama computada (TASK-028 rebanada 2). Antes había un if/else
        // escrito a medida del filtro «parcial»; con un segundo filtro computado
        // ese bloque —búsqueda con tope, ComputedFilter, paginator, isTruncated—
        // se habría duplicado entero, que es cómo se propagan los defectos D4.
        $computedKeys = ComputedPredicates::activeKeys($query);

        if ([] === $constrainedIds) {
            // The core ignores an empty `id` filter and would list every REA.
            $items = [];
            $this->paginator(0);
            $totalResults = 0;
            $isTruncated = false;
        } elseif ([] !== $computedKeys) {
            // Las representaciones se piden de una vez, acotadas al tope, en vez
            // de resolver ids y releer cada uno: los predicados necesitan el item
            // entero, así que un read por id serían hasta HARD_CAP consultas.
            $fullParams = $searchParams;
            $fullParams['page'] = 1;
            $fullParams['per_page'] = ComputedFilter::HARD_CAP;
            $response = $this->api()->search('items', $fullParams);

            $candidates = [];
            foreach ($response->getContent() as $candidate) {
                $candidates[(int) $candidate->id()] = $candidate;
            }

            $predicate = ComputedPredicates::predicate($computedKeys, $candidates, $query, $this->integrityChecker);
            $filtered = $this->computedFilter->apply(
                array_keys($candidates),
                $predicate,
                (int) ($query['page'] ?? 1),
                (int) $this->settings->get('pagination_per_page', 25)
            );
            $items = array_map(static fn (int $id) => $candidates[$id], $filtered['ids']);
            $this->paginator($filtered['total']);
            $totalResults = $filtered['total'];
            // `$filtered['truncated']` está aquí por CONTRATO de ComputedFilter (su
            // API lo expone, así que se respeta), pero con $fullParams['per_page'] =
            // HARD_CAP nunca se dispara en esta llamada: ComputedFilter aplica ese
            // mismo tope internamente, así que su propio truncado no puede activarse
            // sobre una lista que ya venía acotada a HARD_CAP. Quien de verdad detecta
            // que se ha recortado el catálogo es la comparación siguiente: si la
            // búsqueda base ya devolvía más de HARD_CAP candidatos antes de aplicar el
            // predicado computado, el aviso de "resultado acotado" debe mostrarse.
            $isTruncated = $filtered['truncated']
                || $response->getTotalResults() > ComputedFilter::HARD_CAP;
        } else {
            $response = $this->api()->search('items', $searchParams);
            $items = $response->getContent();
            $this->paginator($response->getTotalResults());
            $totalResults = $response->getTotalResults();
            $isTruncated = false;
        }

        // Estado de integridad de las filas visibles, para el riel de ADR-0014.
        // Con la comprobación de enlaces apagada (D-7) esto son lecturas en
        // memoria; la columna lo recalcula por su cuenta porque el mecanismo
        // nativo de columnas no ofrece un canal para pasárselo.
        $integrityStatuses = [];
        foreach ($items as $item) {
            $integrityStatuses[(int) $item->id()] = $this->integrityChecker
                ->check($item, false)
                ->getStatus();
        }

        // CSRF: token por sesión, consumido por setVisibilityAction via JS.
        $session = new SessionContainer('OERManager');
        if (empty($session->visibilityCsrfToken)) {
            $session->visibilityCsrfToken = bin2hex(random_bytes(16));
        }

        $view = new ViewModel();
        $view->setTemplate('oer-manager/admin/index/index');
        $view->setVariable('items', $items);
        $view->setVariable('query', $query);
        $view->setVariable('isTruncated', $isTruncated);
        $view->setVariable('integrityStatuses', $integrityStatuses);
        // Lote de gobernanza (TASK-028 slice 4): la franja «seleccionar los N
        // que coinciden» necesita el total del filtro, y el botón solo se pinta
        // a quien podría usarlo (el endpoint vuelve a comprobarlo).
        $view->setVariable('totalResults', (int) $totalResults);
        $view->setVariable(
            'canBatchGovernance',
            (bool) $this->acl->userIsAllowed(GovernanceBatchController::class, 'preview')
        );
        // TASK-011: the batch AI proposal button, only where it can be used.
        $view->setVariable(
            'canBatchAi',
            $this->aiEnabled() && (bool) $this->acl->userIsAllowed(AiBatchController::class, 'preview')
        );
        // D1: si el vocabulario degrada, la plantilla cae a texto libre.
        $view->setVariable('resourceTypeValues', $this->resourceTypeVocab->values());
        // CSRF de visibilidad (QA TASK-003) y de la confirmación del
        // re-catalogador (TASK-004, I4): mecanismos independientes.
        $view->setVariable('csrfToken', $session->visibilityCsrfToken);
        $view->setVariable('recatalogCsrf', $this->csrfValidator()->getHash());
        // Pre-relleno IA (TASK-010): solo si la conexión LLM está activa y con modelo.
        $view->setVariable('aiEnabled', $this->aiEnabled());
        return $view;
    }

    /**
     * «Mis propuestas» (TASK-067, ADR-0023 §3): the proposer's own REA
     * (`owner_id` = user), newest first, with their status and the reason of a
     * rejection, discard or unpublication. A page of its own: the proposer has
     * no privilege on the master view. One search per page; status and note
     * come from the representations already loaded (an owner reads the
     * private values of their own items). Under isolation only items in the
     * user's granted sites are listed.
     *
     * Each row opens the same detail panel as the master view (TASK-035 §3),
     * where the proposer re-catalogues their own Borrador or Rechazado REA;
     * RecatalogRule decides item by item.
     */
    public function myProposalsAction()
    {
        $identity = $this->identity();
        $items = [];
        $total = 0;
        $rights = [];
        $params = $this->masterViewQuery->buildSearchParams([]);
        $hasClass = !array_key_exists('resource_class_id', $params) || null !== $params['resource_class_id'];
        if ($identity && $hasClass) {
            $params['owner_id'] = (int) $identity->getId();
            $params['sort_by'] = 'modified';
            $params['sort_order'] = 'desc';
            $params['page'] = max(1, (int) $this->params()->fromQuery('page', 1));
            $params['per_page'] = (int) $this->settings->get('pagination_per_page', 25);
            $response = $this->api()->search('items', $params);
            $items = $response->getContent();
            $total = (int) $response->getTotalResults();
            foreach ($items as $item) {
                $rights[(int) $item->id()] = $this->proposalRights($item);
            }
        }
        $this->paginator($total);

        $view = new ViewModel();
        $view->setTemplate('oer-manager/admin/index/my-proposals');
        $view->setVariable('items', $items);
        $view->setVariable('rights', $rights);
        $view->setVariable('total', $total);
        $view->setVariable('recatalogCsrf', $this->csrfValidator()->getHash());
        return $view;
    }

    /**
     * What the owner may do with a REA of theirs, in the list and in the drawer
     * (TASK-099). ADR-0026 §8: a proposal in the queue is not editable by its
     * proposer, who withdraws it. `continueUrl` is the wizard, which resumes a
     * private Borrador or Rechazado REA (ReaWizardController::resumable()).
     *
     * @return array{mayEdit:bool, mayWithdraw:bool, continueUrl:?string, siteUrl:?string,
     *     usage:?array{open:int, download:int}, recordUrl:?string}
     */
    private function proposalRights(ItemRepresentation $item): array
    {
        $identity = $this->identity();
        $status = $this->workflowService->statusOf($item);
        $state = new ReaState(
            (int) $item->id(),
            $item->resourceClass()?->term(),
            array_keys($item->sites()),
            $status,
            (bool) $item->isPublic(),
            $item->owner()?->id()
        );
        $actor = Actor::fromRole((string) $identity->getRole(), (int) $identity->getId());
        $canContinue = WorkflowStatus::canPropose($status, (bool) $item->isPublic())
            && $item->userIsAllowed('update')
            && $this->acl->userIsAllowed(ReaWizardController::class, 'index');
        return [
            'mayEdit' => null === ReaWritePolicy::denial(ReaWritePolicy::EDIT, $state, $actor),
            'mayWithdraw' => WorkflowStatus::canWithdraw($status),
            'continueUrl' => $canContinue
                ? $this->url()->fromRoute(ReaWizardController::ROUTE) . '?id=' . (int) $item->id()
                : null,
            'siteUrl' => $url = $this->publicUrl($item),
            // TASK-113: null while it is not counted, or for a REA nobody can open.
            'usage' => null === $url || null === ($totals = $this->usageCounter?->totals())
                ? null
                : $totals[(int) $item->id()] ?? ['open' => 0, 'download' => 0],
            'recordUrl' => null !== $url
                && $this->settings->get(GovernanceSettings::PUBLICATION_RECORD)
                && null !== PublicationRecord::of($item)
                ? $this->url()->fromRoute('admin/oer-manager', ['action' => 'publication-record'])
                    . '?id=' . (int) $item->id()
                : null,
        ];
    }

    /** The record of publication, to print or save (TASK-113, ADR-0052): only for the REA's owner. */
    public function publicationRecordAction()
    {
        $item = $this->settings->get(GovernanceSettings::PUBLICATION_RECORD) ? $this->panelItem() : null;
        $url = null !== $item && $this->isOwner($item) ? $this->publicUrl($item, true) : null;
        $record = null === $url ? null : PublicationRecord::of($item);
        if (null === $record) {
            return $this->rowNotFound();
        }
        return $this->rowView('oer-manager/admin/index/publication-record', $record + [
            'url' => $url,
            'proposer' => (string) $this->identity()->getName(),
            'issuer' => (string) $this->settings->get('installation_title', ''),
        ]);
    }

    /** The page of a public REA on the REA site, or null when a visitor would not reach it. */
    private function publicUrl(ItemRepresentation $item, bool $absolute = false): ?string
    {
        $site = $item->isPublic() ? ($item->sites()[$this->reaSite->governingSiteId()] ?? null) : null;
        return null !== $site && $site->isPublic() ? (string) $item->siteUrl($site->slug(), $absolute) : null;
    }

    /**
     * The drawer for the REA's own owner (TASK-099, ADR-0042), or null for
     * anyone else. `profile` tells a proposer, whose drawer starts with the
     * resource, from a curator looking at a REA of their own.
     *
     * @return array<string, mixed>|null
     */
    private function ownerPanel(ItemRepresentation $item, ?string $status): ?array
    {
        if (!$this->isOwner($item)) {
            return null;
        }
        $may = fn (string $privilege): bool => (bool) $this->acl->userIsAllowed(self::class, $privilege);
        $rights = $this->proposalRights($item);
        return [
            'isProposer' => RecatalogRule::PROPOSER === RecatalogRule::profile((string) $this->identity()->getRole()),
            'mayEdit' => $rights['mayEdit'],
            'continueUrl' => $rights['continueUrl'],
            'siteUrl' => $rights['siteUrl'],
            'canPropose' => WorkflowStatus::canPropose($status, (bool) $item->isPublic())
                && $item->userIsAllowed('update') && $may('propose'),
            'canWithdraw' => $rights['mayWithdraw'] && $may('withdraw-proposal'),
            'proposeUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'propose']),
            'withdrawUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'withdraw-proposal']),
            'declaration' => ResponsibleDeclaration::from($this->settings)->forForm(),
            'note' => implode(' — ', array_map(
                static fn ($value): string => (string) $value->value(),
                $item->value(WorkflowStatus::NOTE_TERM, ['all' => true, 'default' => []])
            )),
        ];
    }

    /**
     * One row of the master view (TASK-094), asked for when the drawer leaves a
     * REA that was changed in it. The page's own filters come in the query, so
     * the row says whether the REA still matches them. Read only: no CSRF.
     */
    public function rowAction()
    {
        $item = $this->panelItem();
        if (null === $item) {
            return $this->rowNotFound();
        }
        return $this->rowView('oer-manager/admin/index/row', [
            'item' => $item,
            'integrityStatus' => $this->integrityChecker->check($item, false)->getStatus(),
            'matchesFilter' => $this->matchesFilter(
                $item,
                MasterViewQuery::normalizeQuery($this->params()->fromQuery())
            ),
        ]);
    }

    /** One row of «Mis propuestas» (TASK-094): the user's own REA only. */
    public function myProposalsRowAction()
    {
        $item = $this->panelItem();
        if (null === $item || !$this->isOwner($item)) {
            return $this->rowNotFound();
        }
        return $this->rowView('oer-manager/admin/index/my-proposals-row', [
            'item' => $item,
            'recatalogCsrf' => $this->csrfValidator()->getHash(),
        ] + $this->proposalRights($item));
    }

    private function rowView(string $template, array $variables): ViewModel
    {
        $view = new ViewModel($variables);
        $view->setTerminal(true);
        $view->setTemplate($template);
        return $view;
    }

    /** An error status, so that the page keeps the row it has and says it may be out of date. */
    private function rowNotFound()
    {
        $response = $this->getResponse();
        $response->setStatusCode(404);
        return $response;
    }

    /**
     * The REA would still be listed by the master view with these filters: the
     * same search as indexAction(), narrowed to one id.
     *
     * @param array<string,mixed> $query normalized
     */
    private function matchesFilter(ItemRepresentation $item, array $query): bool
    {
        $id = (int) $item->id();
        // Where the REA falls in the list is not whether it belongs to it.
        unset($query['page'], $query['sort_by'], $query['sort_order']);
        $constrainedIds = $this->idConstraintResolver->resolve($query);
        if (null !== $constrainedIds && !in_array($id, $constrainedIds, true)) {
            return false;
        }
        $params = $this->masterViewQuery->buildSearchParams($query);
        $params['id'] = [$id];
        if ([] === $this->api()->search('items', $params)->getContent()) {
            return false;
        }
        $predicate = ComputedPredicates::predicate(
            ComputedPredicates::activeKeys($query),
            [$id => $item],
            $query,
            $this->integrityChecker
        );
        return $predicate($id);
    }

    /**
     * Búsqueda avanzada de la vista maestra (TASK-028, D-5): los filtros que no
     * caben en la barra rápida. Solo pinta el formulario; el filtrado lo hace
     * indexAction con los mismos parámetros GET.
     */
    public function searchAction()
    {
        $query = MasterViewQuery::normalizeQuery($this->params()->fromQuery());

        // Los filtros curriculares llegan como id: se resuelve su título para que
        // el chip precargado diga qué se está filtrando y no un número.
        $titles = [];
        foreach (['stage', 'subject', 'project', 'axis'] as $key) {
            $id = (int) ($query[$key] ?? 0);
            if ($id <= 0) {
                continue;
            }
            try {
                $titles[$key] = (string) $this->api()->read('items', $id)->getContent()->displayTitle();
            } catch (\Exception $e) {
                // El término ya no existe: el chip se queda con el id.
            }
        }

        $view = new ViewModel();
        $view->setTemplate('oer-manager/admin/index/search');
        $view->setVariable('query', $query);
        $view->setVariable('resourceFilterTitles', $titles);
        $view->setVariable('itemSets', $this->masterViewQuery->learningResourceItemSets());
        $courses = [];
        foreach (
            $this->curriculumSearch->searchDimension(
                MasterViewQuery::SEARCHABLE_FILTER_DIMENSIONS['stage'],
                '',
                [],
                self::SEARCH_LIST_LIMIT
            ) as $course
        ) {
            $courses[$course['parentTitle']][$course['id']] = $course['title'];
        }
        $view->setVariable('courses', $courses);
        $view->setVariable(
            'axes',
            array_column($this->curriculumSearch->searchAxes('', self::SEARCH_LIST_LIMIT), 'title', 'id')
        );
        $view->setVariable('licences', $this->configChoices?->licences() ?? []);
        $view->setVariable('resourceTypeValues', $this->resourceTypeVocab->values());
        // TASK-070: «Sin campo obligatorio» is offered only with a readable REA template.
        $view->setVariable('requiredFieldsAvailable', $this->idConstraintResolver->hasRequiredFields());
        return $view;
    }

    /**
     * Cambia is_public individual o en lote (ADR-0005 §7). Reusa el permiso
     * nativo de edición del item: la API deniega por sí misma a quien no
     * pueda editar (NFR-003 en v1; matriz rol×acción propia → TASK-004).
     */
    public function setVisibilityAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }

        $token = $this->params()->fromPost('oer_visibility_csrf', '');
        $session = new SessionContainer('OERManager');
        if (
            empty($token)
            || empty($session->visibilityCsrfToken)
            || !hash_equals($session->visibilityCsrfToken, $token)
        ) {
            $this->getResponse()->setStatusCode(403);
            return new JsonModel(['error' => 'Invalid CSRF token']);
        }

        $isPublic = (bool) $this->params()->fromPost('is_public');
        $id = $this->params()->fromPost('id');
        $ids = $id ? [$id] : (array) $this->params()->fromPost('resource_ids', []);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        $updated = [];
        $denied = [];
        $skipped = [];
        foreach ($ids as $resourceId) {
            // A governed REA changes visibility only through the workflow.
            if ($this->reaStateReader->item($resourceId)->governed($this->reaSite->governingSiteId())) {
                $skipped[] = $resourceId;
                continue;
            }
            try {
                $this->api()->update('items', $resourceId, ['o:is_public' => $isPublic], [], ['isPartial' => true]);
                $updated[] = $resourceId;
            } catch (PermissionDeniedException | ValidationException $e) {
                $denied[] = $resourceId;
            }
        }

        return new JsonModel([
            'is_public' => $isPublic,
            'updated' => $updated,
            'denied' => $denied,
            'skipped' => $skipped,
            'message' => $skipped ? ReaWritePolicy::message(ReaWritePolicy::VISIBILITY_CODE) : '',
        ]);
    }

    /**
     * Autocomplete de items-término del currículo (NFR-004): búsqueda
     * incremental, nunca el árbol completo. dimension='relation' busca ejes
     * temáticos; el resto, alineamiento curricular (ADR-0006).
     */
    public function searchTermsAction()
    {
        $dimension = (string) $this->params()->fromQuery('dimension', '');
        $text = (string) $this->params()->fromQuery('q', '');
        // Cardinalidad múltiple (PEND-007): cada ancestro puede llegar como
        // escalar o como lista (`etapa[]=1&etapa[]=2`); CurriculumSearch la
        // normaliza, aquí se pasa tal cual.
        $context = [
            'etapa' => $this->params()->fromQuery('etapa'),
            'level' => $this->params()->fromQuery('level'),
            'about' => $this->params()->fromQuery('about'),
        ];

        if ($this->params()->fromQuery('browse')) {
            return new JsonModel($this->browseTerms($dimension, $context));
        }

        if ('etapa' === $dimension) {
            $results = $this->curriculumSearch->searchEtapas($text);
        } elseif ('dcterms:relation' === $dimension) {
            $results = $this->curriculumSearch->searchAxes($text);
        } else {
            $results = $this->curriculumSearch->searchDimension($dimension, $text, $context);
        }

        return new JsonModel(['results' => $results]);
    }

    /**
     * Every child of one parent, without text (TASK-065 B8 addendum). Bounded
     * (NFR-004): only the stages are listed without a parent; any other
     * dimension needs a valid parent id, or nothing is queried.
     *
     * @param array<string,mixed> $context
     * @return array{results:list<array<string,mixed>>,error?:string}
     */
    private function browseTerms(string $dimension, array $context): array
    {
        if ('etapa' === $dimension) {
            return ['results' => $this->curriculumSearch->searchEtapas('', self::BROWSE_LIMIT)];
        }
        // TASK-077: the wizard ticks thematic axes from the whole list (72 today).
        if ('dcterms:relation' === $dimension) {
            // TASK-086: with course subjects, only the axes they suggest.
            $about = CurModel::ids($context['about'] ?? null);
            if ([] !== $about) {
                return ['results' => $this->curriculumSearch->suggestAxes($about)];
            }
            return ['results' => $this->curriculumSearch->searchAxes('', self::BROWSE_LIMIT)];
        }
        if (null === CurModel::scopeFor($dimension, $context)) {
            return ['results' => [], 'error' => 'parent_required'];
        }
        return ['results' => $this->curriculumSearch->searchDimension($dimension, '', $context, self::BROWSE_LIMIT)];
    }

    /**
     * Knowledge and criteria trees of the chosen course subjects (TASK-064
     * slice 4). Read only, like `search-terms`: no CSRF, same ACL (curators).
     *
     * `about` holds the chosen `cur:MateriaCurso` ids (multiple cardinality,
     * one tree per id); each is validated by class and curriculum set, and an
     * id that fails comes back in `invalid` instead of a tree. `linked` holds
     * the knowledge/criteria ids the panel shows, so the ones that are retired
     * come back marked (they are not in any tree: only current terms are).
     * Bounded (NFR-004): one course subject is ≤119 knowledge and ≤30 criteria.
     */
    public function curriculumTreeAction()
    {
        $about = CurModel::ids($this->params()->fromQuery('about'));
        if (count($about) > self::MAX_TREE_SUBJECTS) {
            return new JsonModel(['error' => 'too_many', 'trees' => [], 'invalid' => [], 'retired' => []]);
        }
        $trees = [];
        $invalid = [];
        foreach ($about as $id) {
            $tree = $this->curriculumTerms->courseSubjectTree($id);
            if (null === $tree) {
                $invalid[] = $id;
                continue;
            }
            $trees[] = $tree;
        }
        $linked = array_slice(CurModel::ids($this->params()->fromQuery('linked')), 0, self::MAX_TREE_LINKED);

        return new JsonModel([
            'trees' => $trees,
            'invalid' => $invalid,
            'retired' => $this->curriculumTerms->retiredTerms($linked),
        ]);
    }

    /**
     * Previsualización del re-catalogador (sin escribir): diff actual→propuesto
     * por property, con destinos inválidos marcados.
     */
    public function recatalogPreviewAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }

        $id = (int) $this->params()->fromPost('id');
        // TASK-035 §2: the same rule as the write, so a preview never shows
        // a change the user could not confirm.
        $refusal = $this->recatalogRefusal($id);
        if (null !== $refusal) {
            return new JsonModel($refusal + ['diff' => null]);
        }
        $alignment = $this->collectAlignment();

        return new JsonModel(['diff' => $this->recatalogService->preview($id, $alignment)]);
    }

    /**
     * Confirmación del re-catalogador: escribe el alineamiento propuesto con
     * auditoría dcterms (ADR-0002). La ACL la impone onBootstrap (editor+); la
     * API deniega además por permiso nativo de edición del item.
     */
    public function recatalogApplyAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }

        // CSRF: escritura masiva de RDF, no fiarse solo de la ACL (NFR-003).
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['updated' => false, 'error' => 'csrf']);
        }

        $id = (int) $this->params()->fromPost('id');
        $refusal = $this->recatalogRefusal($id);
        if (null !== $refusal) {
            return new JsonModel($refusal);
        }
        $alignment = $this->collectAlignment();
        $justifications = $this->collectJustifications();
        $identity = $this->identity();
        $contributor = $identity ? $identity->getName() : 'unknown';

        try {
            $result = $this->recatalogService->apply($id, $alignment, $contributor, $justifications);
        } catch (PermissionDeniedException $e) {
            return new JsonModel(['updated' => false, 'error' => 'denied']);
        } catch (MissingRequiredFieldsException $e) {
            return $this->missingRequired($e);
        } catch (\RuntimeException $e) {
            // Excepción de dominio (destinos inválidos): mensaje seguro y útil.
            return new JsonModel(['updated' => false, 'error' => $e->getMessage()]);
        } catch (\Exception $e) {
            // Inesperada: registrar el detalle, no filtrarlo al cliente (I2).
            $this->logger->err('OERManager recatalog apply item ' . $id . ': ' . $e->getMessage());
            return new JsonModel(['updated' => false, 'error' => 'unexpected']);
        }

        return new JsonModel($this->dropStoredProposal($id, $result));
    }

    /**
     * Escritura de las cinco properties de gobernanza (RF-015, TASK-028
     * rebanada 3b): licencia, autoría, editor, titular de derechos y fuente.
     * Mismas guardas que `recatalogApplyAction()` (CSRF, ACL vía onBootstrap,
     * excepción de dominio con su propio mensaje, cualquier otra registrada
     * y no filtrada al cliente — I2).
     *
     * Los errores de validación de `GovernanceService::apply()` llegan como
     * `{updated:false, errors:{term:code}}` y se devuelven tal cual, para que
     * el formulario los pinte junto a cada campo.
     *
     * Lee-tras-escribir (ruling de esta tarea): tras un apply que sí escribe,
     * la respuesta la construye `GovernanceService::read()` sobre el item ya
     * releído, no lo que la petición pidió escribir — así el panel repinta
     * lo que el catálogo realmente tiene.
     */
    public function governanceApplyAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }

        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['updated' => false, 'error' => 'csrf']);
        }

        $id = (int) $this->params()->fromPost('id');
        if (!$this->isGovernedRea($id)) {
            return new JsonModel(['updated' => false, 'error' => 'not_found', 'message' => self::NOT_FOUND_MESSAGE]);
        }
        $raw = $this->collectGovernanceFields();
        $identity = $this->identity();
        $contributor = $identity ? $identity->getName() : 'unknown';

        try {
            $result = $this->governanceService->apply($id, $raw, $contributor);
        } catch (PermissionDeniedException $e) {
            return new JsonModel(['updated' => false, 'error' => 'denied']);
        } catch (MissingRequiredFieldsException $e) {
            return $this->missingRequired($e);
        } catch (\RuntimeException $e) {
            // Excepción de dominio: mensaje seguro y útil.
            return new JsonModel(['updated' => false, 'error' => $e->getMessage()]);
        } catch (\Exception $e) {
            // Inesperada: registrar el detalle, no filtrarlo al cliente (I2).
            $this->logger->err('OERManager governance apply item ' . $id . ': ' . $e->getMessage());
            return new JsonModel(['updated' => false, 'error' => 'unexpected']);
        }

        if (true !== ($result['updated'] ?? false)) {
            // Validación fallida, nada que limpiar o sin cambios: el propio
            // resultado de apply() ya es la respuesta completa.
            return new JsonModel($result);
        }

        try {
            $item = $this->api()->read('items', $id)->getContent();
        } catch (\Exception $e) {
            $this->logger->err(
                'OERManager governance apply item ' . $id . ': releer tras escribir — ' . $e->getMessage()
            );
            return new JsonModel(['updated' => false, 'error' => 'unexpected']);
        }

        $integrity = $this->integrityChecker->check($item, true);

        return new JsonModel(array_merge(
            ['updated' => true],
            $this->governanceService->read($item),
            [
                'integrity' => ['status' => $integrity->getStatus(), 'issues' => $integrity->getIssues()],
                'event' => $result['event'] ?? null,
            ]
        ));
    }

    /**
     * Configuración del módulo (TASK-029). Vivía en el listado de Módulos, a la
     * que solo se llegaba por *Módulos → OER Manager → Configurar*; ahora cuelga
     * del menú lateral, junto a la vista maestra que es donde se trabaja.
     *
     * La ACL la impone `Module::onBootstrap` con el privilegio `config`, que
     * desde TASK-067 solo tiene global_admin (ADR-0023): aquí se gobiernan la
     * clave API del LLM y los vocabularios de todo el catálogo, así que no es
     * una acción de curación.
     *
     * El CSRF lo ponía Omeka en la página de Módulos; al servir el formulario
     * por nuestra cuenta hay que ponerlo nosotros (lo añade `ConfigForm::init`).
     */
    public function configAction()
    {
        /** @var ConfigForm $form */
        $form = $this->formElementManager->get(ConfigForm::class);
        $settings = $this->settings;
        $shown = ConfigPayload::read(
            static fn (string $key, mixed $default = null): mixed => $settings->get($key, $default)
        );
        // ADR-0043: the page edits it with a visual editor, which would join the lines of a plain text.
        $shown[GovernanceSettings::DECLARATION_TEXT] = DeclarationHtml::toHtml(
            GovernanceSettings::parseDeclaration($shown[GovernanceSettings::DECLARATION_TEXT])
        );
        $form->setData($shown);

        if ($this->getRequest()->isPost()) {
            $shown = $post = $this->params()->fromPost();
            $form->setData($post);
            if ($form->isValid()) {
                [$toSave, $rejected] = ConfigPayload::checkTargets(
                    ConfigPayload::write($post),
                    $this->curriculumTerms,
                    $this->reaSite
                );
                foreach ($rejected as $key => $id) {
                    $this->messenger()->addError(new Message(self::REJECTED_TARGET[$key], $id));
                }
                foreach ($toSave as $key => $value) {
                    $settings->set($key, $value);
                }
                $this->messenger()->addSuccess('Configuración guardada.'); // @translate
                // Redirect tras POST: recargar no reenvía el formulario, y el
                // campo de la clave API vuelve a pintarse vacío (write-only).
                return $this->redirect()->toRoute('admin/oer-manager', ['action' => 'config']);
            }
            $this->messenger()->addFormErrors($form);
        }

        $choices = $this->configChoices?->all() ?? [];
        $form->offer($choices, $shown);
        if (
            array_key_exists(GovernanceSettings::LICENCE_VOCAB_ID, $choices)
            && null === $choices[GovernanceSettings::LICENCE_VOCAB_ID]
        ) {
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            $this->messenger()->addWarning('No se han podido leer los vocabularios de Custom Vocab: comprueba que el módulo está activo. Los valores guardados se conservan.'); // @translate
        }

        if (null === $this->reaSite->siteId()) {
            $this->messenger()->addWarning(
                'Sin sitio REA configurado: el aviso «Recurso educativo sin sitio REA» no se evalúa.' // @translate
            );
        }
        if (null === ResponsibleDeclaration::from($this->settings)->forForm()) {
            $this->messenger()->addWarning(
                'Sin declaración responsable: proponer un recurso educativo no pide aceptar ninguna.' // @translate
            );
        }
        foreach ([...$this->curriculumSiteWarnings(), ...$this->typeExtensionWarnings()] as [$template, $args]) {
            $this->messenger()->addWarning(new Message($template, ...$args));
        }

        $view = new ViewModel();
        $view->setVariable('form', $form);
        // TASK-076, TASK-085: the separate «Recalcular» form posts to resync-derived.
        $view->setVariable('resyncCsrf', $this->csrfValidator()->getHash());
        return $view;
    }

    /**
     * TASK-082: the stored lines the wizard ignores, so a renamed type or a
     * typing mistake is seen here and not as a suggestion that never comes.
     *
     * @return list<array{0:string, 1:list<string>}>
     */
    private function typeExtensionWarnings(): array
    {
        $parsed = ResourceTypeExtensions::parse($this->settings->get(GovernanceSettings::RESOURCE_TYPE_EXTENSIONS));
        $warnings = [];
        foreach ($parsed['invalid'] as $line) {
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            $warnings[] = ['Tipo sugerido según el fichero: no se entiende la línea «%s», o repite una extensión.', [$line]]; // @translate
        }
        $vocabulary = $this->resourceTypeVocab->values();
        foreach ([] === $vocabulary ? [] : ResourceTypeExtensions::unknownTypes($parsed['map'], $vocabulary) as $type) {
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            $warnings[] = ['Tipo sugerido según el fichero: «%s» no está en el vocabulario de tipos de recurso.', [$type]]; // @translate
        }
        return $warnings;
    }

    /**
     * TASK-076, TASK-085: dispatches ResyncDerivedValues (stage subject and
     * REA seal). Global administrator only (ReaAcl::ADMIN_ONLY), POST with the
     * CSRF token of the configuration page.
     */
    public function resyncDerivedAction()
    {
        $back = ['admin/oer-manager', ['action' => 'config']];
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute(...$back);
        }
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            $this->messenger()->addError('El formulario ha caducado; vuelve a intentarlo.'); // @translate
            return $this->redirect()->toRoute(...$back);
        }
        try {
            $job = $this->jobDispatcher->dispatch(\OERManager\Job\ResyncDerivedValues::class);
        } catch (\Exception $e) {
            $this->logger->err('OERManager resync derived values dispatch: ' . $e->getMessage());
            $this->messenger()->addError('No se pudo lanzar el recálculo de los valores derivados.'); // @translate
            return $this->redirect()->toRoute(...$back);
        }
        $this->messenger()->addSuccess(new Message(
            'Recálculo de los valores derivados lanzado (trabajo %d). El resultado queda en su registro.', // @translate
            (int) $job->getId()
        ));
        return $this->redirect()->toRoute(...$back);
    }

    /**
     * TASK-069 (c): what is outside the «Currículo» site, only when
     * IsolatedSites is installed (its `site_editor` role exists).
     *
     * @return list<array{0:string,1:list<int>}>
     */
    private function curriculumSiteWarnings(): array
    {
        if (null === $this->curriculumSite) {
            return [];
        }
        $isolated = (bool) $this->acl->hasRole(\OERManager\Permissions\ReaAcl::SITE_EDITOR);
        $siteId = GovernanceSettings::parseId($this->settings->get(CurriculumSite::SETTING));
        if (!$isolated || null === $siteId) {
            return $this->curriculumSite->warnings($isolated, $siteId, null, null, null);
        }
        return $this->curriculumSite->warnings(
            true,
            $siteId,
            $this->curriculumTerms->schemeId(),
            $this->curriculumTerms->retiredSetId(),
            GovernanceSettings::parseId($this->settings->get(CurriculumSearch::AXIS_SETTING))
        );
    }

    /**
     * Último evento de curación del item (TASK-007, ADR-0015), para que el panel
     * sepa si hay algo que deshacer y de cuándo. Solo lectura: sin CSRF, mismo
     * criterio que el preview. La ACL la impone onBootstrap (editor+).
     */
    public function recatalogLastEventAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }

        $id = (int) $this->params()->fromPost('id');
        // Nothing to undo for whom the rule refuses (TASK-035 §2): the panel
        // then offers no undo, and a Descartado REA stays read only. Nor for a
        // proposer whose last event is a curator's governance change.
        if (null !== ($this->recatalogRefusal($id) ?? $this->governanceUndoRefusal($id))) {
            return new JsonModel(['event' => null]);
        }
        try {
            $event = $this->recatalogService->lastEvent($id);
        } catch (\Exception $e) {
            return new JsonModel(['event' => null]);
        }
        if (null === $event) {
            return new JsonModel(['event' => null]);
        }

        // El payload no sale al cliente: solo lo necesita el servidor al deshacer.
        return new JsonModel(['event' => [
            'when' => $event['when'],
            'contributor' => $event['contributor'],
            'summary' => $event['summary'],
        ]]);
    }

    /**
     * Panel de detalle completo (TASK-032): ficha, miniatura, medios, anclaje
     * agrupado e integridad, en una sola llamada autenticada.
     *
     * Va por el servidor por obligación, no por comodidad: la miniatura no
     * viaja en el JSON del item, `o:media` solo trae ids sin nombre ni tipo ni
     * tamaño, y el drawer cargaba con `fetch(apiUrl)` SIN autenticar — el
     * primer REA que se pusiera en privado habría dejado de abrir su panel.
     *
     * El historial NO viene aquí: es lo caro y nace plegado (drawer-history).
     *
     * Solo lectura: sin CSRF. La comprobación de enlaces va ENCENDIDA —al
     * contrario que en la tabla— porque aquí es un item a la vez.
     */
    public function drawerDetailsAction()
    {
        // HTML y no JSON (ADR-0017 §1): el sidebar del core hace `$.get(url)` y
        // `.html(data)` sobre `.sidebar-content`, así que es un mecanismo de
        // HTML servido. `setTerminal(true)` lo saca del layout del admin, igual
        // que hace `Omeka\Controller\Admin\ItemController::showDetailsAction`.
        $view = new ViewModel();
        $view->setTerminal(true);
        $view->setTemplate('oer-manager/admin/index/drawer-details');

        $item = $this->panelItem();
        if (null === $item) {
            // El core NO despacha `o:sidebar-content-loaded` si la petición
            // falla, así que un 500 dejaría el panel mudo. Se responde 200 con
            // el aviso dentro: el curador ve por qué, y el evento se dispara.
            return $view->setVariables([
                'panel' => null,
                'integrity' => null,
                'governance' => null,
                'owner' => null,
                'areas' => PanelAreas::build(null, null),
                'rail' => 'ok',
                'workflowStatus' => null,
                'canReject' => false,
                'canPublish' => false,
                'canDiscard' => false,
                'canUnpublish' => false,
                'canReopen' => false,
                'workflowCsrf' => '',
                'rejectUrl' => '',
                'publishUrl' => '',
                'discardUrl' => '',
                'unpublishUrl' => '',
                'reopenUrl' => '',
                'rejectReasons' => null,
                'discardReasons' => null,
                'governanceApplyUrl' => '',
                'recatalog' => ['allowed' => false, 'reason' => '', 'current' => [], 'aiProposal' => null],
            ]);
        }

        $result = $this->integrityChecker->check($item, true);
        $integrity = [
            'status' => $result->getStatus(),
            'issues' => $result->getIssues(),
        ];
        $panel = $this->itemPanelData->forItem($item);

        // Governance block (RF-015, TASK-028 slice 3b, Task 9 — read view
        // only: the form and its JS wiring are Tasks 10/11). `canEdit` is
        // decided server-side and travels to the view only to show or hide
        // the button: it is NOT access control — the write endpoint
        // (`governanceApplyAction`) checks the permission again.
        $governance = array_merge(
            $this->governanceService->read($item),
            [
                'canEdit' => $this->acl->userIsAllowed(self::class, 'governance-apply'),
                'csrf' => $this->csrfValidator()->getHash(),
            ]
        );

        // Rechazar/publicar desde el drawer (extensión RF-016 post-PR#38):
        // mismo criterio que `Module::addWorkflowActions()` en la página
        // nativa del item — el privilegio de cada acción (TASK-067), no
        // `view-all`, que `site_editor` hereda.
        $status = $this->workflowService->statusOf($item);
        $buttons = WorkflowStatus::available(
            $status,
            (bool) $item->isPublic(),
            fn (string $privilege): bool => (bool) $this->acl->userIsAllowed(self::class, $privilege)
        );

        return $view->setVariables([
            'panel' => $panel,
            'integrity' => $integrity,
            'governance' => $governance,
            'owner' => $this->ownerPanel($item, $status),
            'areas' => PanelAreas::build($panel, $integrity, $governance),
            // El riel del canto del sidebar (ADR-0014 §4). Lo escribe el
            // servidor, que ya conoce el estado: el cliente no tiene que
            // volver a deducirlo de la fila de la tabla.
            'rail' => $result->getStatus(),
            'workflowStatus' => $status,
            'lastReturn' => $this->lastReturn($item, $status),
            'duplicates' => $buttons['canPublish'] ? $this->duplicates($item) : [],
            'canReject' => $buttons['canReject'],
            'canPublish' => $buttons['canPublish'],
            'canDiscard' => $buttons['canDiscard'],
            'canUnpublish' => $buttons['canUnpublish'],
            'canReopen' => $buttons['canReopen'],
            'workflowCsrf' => $this->csrfValidator()->getHash(),
            'rejectUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'reject-proposal']),
            'publishUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'publish-proposal']),
            'discardUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'discard']),
            'unpublishUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'unpublish']),
            'reopenUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'reopen']),
            // TASK-039: the terms each reason form offers; null = free text.
            'rejectReasons' => $this->reasonVocabularies->terms(ReasonVocabularies::REJECT),
            'discardReasons' => $this->reasonVocabularies->terms(ReasonVocabularies::DISCARD),
            // Task 11: the edit form posts here. Computed per render (like
            // rejectUrl/publishUrl above) because `governance.js` only ever
            // receives a DOM root, never the page-level `config` object — see
            // its own file docblock.
            'governanceApplyUrl' => $this->url()->fromRoute('admin/oer-manager', ['action' => 'governance-apply']),
            'recatalog' => $this->recatalogPanel($item, $panel['current'] ?? []),
        ]);
    }

    /**
     * REA like this one, by title or by file name. A warning, never a block: a
     * failed search is logged and leaves the panel as it was.
     *
     * @return list<array{id:int,title:string,reason:string}>
     */
    private function duplicates(ItemRepresentation $item): array
    {
        if (null === $this->duplicateFinder) {
            return [];
        }
        try {
            return $this->duplicateFinder->find(
                (string) $item->displayTitle(''),
                (string) $item->primaryMedia()?->source(),
                (int) $item->id()
            );
        } catch (\Exception $e) {
            $this->logger->err('OERManager duplicates of ' . (int) $item->id() . ': ' . $e->getMessage());
            return [];
        }
    }

    /**
     * ADR-0044: a REA proposed again says when it was given back, why, and what
     * its proposer answered, so the curator does not take it for a new one.
     *
     * @return array{when:string,reason:string,reply:string}|null
     */
    private function lastReturn(ItemRepresentation $item, ?string $status): ?array
    {
        $last = WorkflowStatus::PROPOSED === $status ? WorkflowEvent::lastReturn(WorkflowEvent::of($item)) : null;
        return null === $last ? null : ['when' => CurationHistory::formatWhen($last['when'])] + $last;
    }

    /**
     * What the anchor area offers (TASK-035 §1): the pre-fill of the
     * selectors, read here with the session instead of from `/api`, and the
     * rule's answer for this user and item. Without the re-cataloguing
     * privilege at all there is no reason to show either.
     *
     * @param array<string, list<array{id:int, title:string}>> $current
     * @return array{allowed:bool, reason:string, current:array}
     */
    private function recatalogPanel(ItemRepresentation $item, array $current): array
    {
        if (!$this->acl->userIsAllowed(self::class, 'recatalog-apply')) {
            return ['allowed' => false, 'reason' => '', 'current' => $current, 'aiProposal' => null];
        }
        $code = $this->recatalogDenial($item);
        return [
            'allowed' => null === $code,
            'reason' => RecatalogRule::message($code),
            'current' => $current,
            // TASK-011: only for who may propose with AI (curators), never a proposer.
            'aiProposal' => null === $code && $this->acl->userIsAllowed(self::class, 'ai-propose')
                ? $this->storedProposalView($item)
                : null,
        ];
    }

    /** The stored AI proposal of `$item` for the panel, titles resolved now; null when none is readable. */
    private function storedProposalView(ItemRepresentation $item): ?array
    {
        $proposal = StoredProposal::firstOf(array_map(
            static fn ($value): string => (string) $value->value(),
            $item->value(StoredProposal::TERM, ['all' => true, 'default' => []])
        ));
        if (null === $proposal) {
            return null;
        }
        return StoredProposal::forPanel($proposal, $item->modified(), function (int $id): ?string {
            try {
                return (string) $this->api()->read('items', $id)->getContent()->displayTitle();
            } catch (\Exception $e) {
                return null;
            }
        });
    }

    /** Removes the stored AI proposal after a successful action; never breaks it. */
    private function dropStoredProposal(int $id, array $result): array
    {
        if (!empty($result['updated'])) {
            try {
                $this->storedProposals->remove($id);
            } catch (\Throwable $e) {
                $this->logger->err('OERManager stored AI proposal removal item ' . $id . ': ' . $e->getMessage());
            }
        }
        return $result;
    }

    /**
     * RecatalogRule (TASK-035 §2) for the current user on `$item`: null when
     * allowed, otherwise the refusal code.
     */
    private function recatalogDenial(ItemRepresentation $item): ?string
    {
        $identity = $this->identity();
        return RecatalogRule::denial(
            $this->workflowService->statusOf($item),
            (bool) $item->isPublic(),
            RecatalogRule::profile($identity ? (string) $identity->getRole() : null),
            $this->isOwner($item),
            (bool) $item->userIsAllowed('update')
        );
    }

    /**
     * The refusal every curricular/axes entry of the panel answers before
     * doing anything, or null when the rule allows it.
     *
     * @return array{updated:false, error:string, message:string}|null
     */
    private function recatalogRefusal(int $id): ?array
    {
        $item = $this->workflowItem($id);
        $identity = $this->identity();
        $profile = RecatalogRule::profile($identity ? (string) $identity->getRole() : null);
        // A proposer is told about someone else's REA exactly what they are
        // told about a missing one, as in the panel (security review).
        // The same goes for an item that is not a governed REA (ADR-0026, R10).
        if (
            null === $item || !$this->isGovernedRea($id)
            || RecatalogRule::readDenied($profile, $this->isOwner($item))
        ) {
            return ['updated' => false, 'error' => 'not_found', 'message' => self::NOT_FOUND_MESSAGE];
        }
        $code = $this->recatalogDenial($item);
        return null === $code
            ? null
            : ['updated' => false, 'error' => $code, 'message' => RecatalogRule::message($code)];
    }

    /**
     * The ledger mixes curricular and governance events (ADR-0020) and
     * UndoRouter replays whichever is last: undoing a licence or authorship
     * change needs the governance privilege, which a proposer lacks.
     *
     * @return array{updated:false, error:string, message:string}|null
     */
    private function governanceUndoRefusal(int $id): ?array
    {
        try {
            $event = $this->recatalogService->lastEvent($id);
        } catch (\Exception $e) {
            return null;
        }
        if (
            null === $event
            || 'governance' !== CurationEvent::scopeOf((array) ($event['payload'] ?? []))
            || $this->acl->userIsAllowed(self::class, 'governance-apply')
        ) {
            return null;
        }
        return ['updated' => false, 'error' => 'governance_undo', 'message' => self::GOVERNANCE_UNDO_MESSAGE];
    }

    /**
     * Historial de curación, servido aparte y bajo demanda (TASK-032, P-6).
     *
     * Es la parte cara del panel —una lectura de API por id referenciado— y
     * nace plegado, así que no se paga al abrir la fila sino al desplegarlo.
     */
    public function drawerHistoryAction()
    {
        // La lectura de `panelItem()` ES la comprobación de ACL: `api()->read`
        // deniega por sí sola a quien no pueda leer el item (visibilidad nativa,
        // NFR-003), así que no hace falta una comprobación aparte antes.
        $item = $this->panelItem();
        if (null === $item) {
            // I4 (revisión final de rama): «no se pudo leer» (id inválido, ACL,
            // item borrado) y «se leyó y no hay curaciones» NO pueden compartir
            // el mismo `[]` — es el mismo principio que ya respeta `integrity`
            // devolviendo `null` en drawerDetailsAction. Con `[]` aquí, el
            // cliente pintaba «sin curaciones registradas», que puede ser falso.
            return new JsonModel(['history' => null]);
        }

        return new JsonModel(['history' => $this->recatalogService->history((int) $item->id())]);
    }

    /**
     * Item de la petición, o null si el id no vale, no se puede leer, no es un
     * REA gobernado (ADR-0026, R10) o el
     * usuario es un proponente y el REA no es suyo (revisión de seguridad de
     * TASK-035: misma respuesta que «no existe», para no revelarlo).
     */
    private function panelItem()
    {
        $id = (int) $this->params()->fromQuery('id');
        if ($id <= 0 || !$this->isGovernedRea($id)) {
            return null;
        }
        try {
            $item = $this->api()->read('items', $id)->getContent();
        } catch (\Exception $e) {
            return null;
        }
        $identity = $this->identity();
        $profile = RecatalogRule::profile($identity ? (string) $identity->getRole() : null);
        return RecatalogRule::readDenied($profile, $this->isOwner($item)) ? null : $item;
    }

    /** The current user owns the item. */
    private function isOwner(ItemRepresentation $item): bool
    {
        $identity = $this->identity();
        $owner = $item->owner();
        return null !== $identity && null !== $owner && (int) $owner->id() === (int) $identity->getId();
    }

    /**
     * Deshace el último evento de curación del item (TASK-007, extendido en
     * TASK-028 rebanada 3b): re-catalogación o gobernanza, lo que sea que el
     * evento sea. El endpoint y su contrato JSON no cambian —lo sigue llamando
     * `asset/js/ui/recatalog.js` tal cual—; lo único nuevo es que el trabajo lo
     * reparte `UndoRouter` según el ámbito del propio evento
     * (`CurationEvent::scopeOf()`), en vez de ir siempre a `RecatalogService`.
     * Escribe, así que lleva CSRF y ACL igual que el apply: deshacer no es más
     * privilegiado que hacer, pero tampoco menos (NFR-003).
     */
    public function recatalogUndoAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }

        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['updated' => false, 'error' => 'csrf']);
        }

        $id = (int) $this->params()->fromPost('id');
        $refusal = $this->recatalogRefusal($id) ?? $this->governanceUndoRefusal($id);
        if (null !== $refusal) {
            return new JsonModel($refusal);
        }
        // El curador ya confirmó que el REA cambió por otra vía y aun así quiere
        // revertir; sin esta confirmación explícita el servicio se niega.
        $force = (bool) $this->params()->fromPost('force');
        $identity = $this->identity();
        $contributor = $identity ? $identity->getName() : 'unknown';

        try {
            $result = $this->undoRouter->undo($id, $contributor, $force);
        } catch (PermissionDeniedException $e) {
            return new JsonModel(['updated' => false, 'error' => 'denied']);
        } catch (MissingRequiredFieldsException $e) {
            return $this->missingRequired($e);
        } catch (\RuntimeException $e) {
            return new JsonModel(['updated' => false, 'error' => $e->getMessage()]);
        } catch (\Exception $e) {
            $this->logger->err('OERManager recatalog undo item ' . $id . ': ' . $e->getMessage());
            return new JsonModel(['updated' => false, 'error' => 'unexpected']);
        }

        return new JsonModel($result);
    }

    /**
     * Propuesta IA (TASK-010, ADR-0007): extrae el contenido del item, clasifica
     * con el LLM y devuelve etiquetas+ids por dimensión para PRE-RELLENAR el panel.
     * No escribe nada: la IA propone, el curador confirma (luego usa el apply de
     * 4a). ACL editor+ (onBootstrap) + CSRF; los errores del LLM no se filtran.
     */
    public function aiProposeAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['error' => 'csrf']);
        }
        if (!$this->aiEnabled()) {
            return new JsonModel(['error' => 'disabled']);
        }
        $id = (int) $this->params()->fromPost('id');
        if ($id <= 0) {
            return new JsonModel(['error' => 'id']);
        }
        if (!$this->isGovernedRea($id)) {
            return new JsonModel(['error' => 'not_found']);
        }
        try {
            $item = $this->api()->read('items', $id)->getContent();
        } catch (\Exception $e) {
            return new JsonModel(['error' => 'not_found']);
        }

        // Async (TASK-020): el propose encadena 7-9 llamadas al LLM y puede agotar
        // el timeout del proxy (504, NFR-010). Se ejecuta como Job en 2º plano; el
        // navegador sondea el estado. Aquí solo se despacha y se devuelve el jobId.
        $this->proposalStore->sweepOld(3600); // limpia huérfanos oportunistamente
        try {
            $job = $this->jobDispatcher->dispatch(\OERManager\Job\AiProposeJob::class, [
                'item' => $id,
            ]);
        } catch (\Exception $e) {
            $this->logger->err('OERManager ai propose dispatch item ' . $id . ': ' . $e->getMessage());
            return new JsonModel(['error' => 'dispatch']);
        }

        return new JsonModel(['jobId' => (int) $job->getId()]);
    }

    /**
     * El Job de propose `$jobId` si es del usuario actual; null si no existe,
     * es de otra clase o de otro dueño. No se usa `api()->read('jobs')`: en
     * Omeka 4.2 editor y reviewer —quienes proponen— no pueden leer jobs, ni
     * siquiera los suyos, y site_admin lee los de todos.
     *
     * @return array{class:string, ownerId:?int, status:string}|null
     */
    private function ownAiProposeJob(int $jobId): ?array
    {
        $job = $this->jobLookup->find($jobId);
        $identity = $this->identity();
        $owned = null !== $job && null !== $identity && null !== $job['ownerId']
            && $job['ownerId'] === (int) $identity->getId()
            && \OERManager\Job\AiProposeJob::class === $job['class'];
        return $owned ? $job : null;
    }

    /**
     * Polling del propose asíncrono (TASK-020): devuelve el estado vivo del Job.
     * Cruza el fichero de resultado con el estado nativo del Job para no colgar el
     * sondeo si el Job muriera sin escribir (p. ej. PhpCli mal configurado).
     */
    public function aiProposeStatusAction()
    {
        if (!$this->getRequest()->isPost()) {
            return new JsonModel(['error' => 'method']);
        }
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['error' => 'csrf']);
        }
        $jobId = (int) $this->params()->fromPost('jobId');
        if ($jobId <= 0) {
            return new JsonModel(['error' => 'id']);
        }
        // Control de acceso PRIMERO: solo el dueño ve su propio propose.
        $job = $this->ownAiProposeJob($jobId);
        if (null === $job) {
            return new JsonModel(['error' => 'not_found']);
        }

        $native = $job['status'];
        $finished = in_array($native, ['completed', 'error', 'stopped'], true);

        $state = $this->proposalStore->read($jobId);
        if (null !== $state) {
            // Un `in_progress` con el Job YA terminado es un estado zombi: el Job
            // murió sin escribir su resultado (OOM, proceso matado). Antes se
            // devolvía tal cual y el navegador seguía sondeando «Analizando…»
            // hasta el techo de 12 min: otro cuelgue sin causa visible (TASK-026).
            // El Job escribe SIEMPRE su estado final antes de terminar, así que
            // terminado + in_progress solo puede significar que se murió.
            if ($finished && 'in_progress' === ($state['status'] ?? '')) {
                return new JsonModel(['status' => 'error', 'code' => 'job_died']);
            }
            return new JsonModel($state); // in_progress / completed / error / stopped
        }
        // Sin fichero: cruzar con el estado nativo para no colgar el polling.
        if (in_array($native, ['error', 'stopped'], true)) {
            return new JsonModel(['status' => 'error', 'code' => 'job_' . $native]);
        }
        return new JsonModel(['status' => 'in_progress', 'step' => 'Iniciando…', 'done' => 0, 'total' => 5]);
    }

    /**
     * Cancela un propose asíncrono en marcha (TASK-020). Dispatcher::stop solo pone
     * el estado STOPPING; el Job lo ve entre fases y aborta sin propuesta parcial.
     */
    public function aiProposeCancelAction()
    {
        if (!$this->getRequest()->isPost()) {
            return new JsonModel(['error' => 'method']);
        }
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['error' => 'csrf']);
        }
        $jobId = (int) $this->params()->fromPost('jobId');
        if ($jobId <= 0) {
            return new JsonModel(['error' => 'id']);
        }
        if (null === $this->ownAiProposeJob($jobId)) {
            return new JsonModel(['error' => 'not_found']);
        }
        try {
            $this->jobDispatcher->stop($jobId);
        } catch (\Exception $e) {
            return new JsonModel(['error' => 'not_found']);
        }
        return new JsonModel(['stopped' => true]);
    }

    /**
     * ¿La asistencia IA está activa y CONFIGURADA de forma completa? Toggle +
     * modelo, y además base URL cuando el proveedor OpenAI-compatible la exige
     * (revisión adversaria, finding #5: no mostrar el botón si la llamada va a
     * fallar siempre por falta de base URL).
     */
    private function aiEnabled(): bool
    {
        if (!$this->settings->get(LlmSettings::ENABLED)) {
            return false;
        }
        if ('' === trim((string) $this->settings->get(LlmSettings::MODEL))) {
            return false;
        }
        $provider = (string) $this->settings->get(LlmSettings::PROVIDER, LlmSettings::PROVIDER_ANTHROPIC);
        if (
            LlmSettings::PROVIDER_OPENAI === $provider
            && '' === trim((string) $this->settings->get(LlmSettings::BASE_URL))
        ) {
            return false;
        }
        return true;
    }

    /**
     * Recoge del POST solo las properties de alineamiento conocidas (ADR-0004),
     * cada una con su lista de ids de item-término.
     *
     * @return array<string,array<int|string>>
     */
    private function collectAlignment(): array
    {
        $posted = (array) $this->params()->fromPost('alignment', []);
        $alignment = [];
        foreach (RecatalogService::ALIGNMENT_TERMS as $term) {
            if (array_key_exists($term, $posted)) {
                $alignment[$term] = (array) $posted[$term];
            }
        }
        return $alignment;
    }

    /**
     * Recoge del POST la justificación IA por saber/criterio (TASK-023): mapa
     * term => {itemId => texto}, solo para lrmi:teaches/lrmi:assesses. El POST es
     * manipulable, así que se castea el id a int, se acota el texto y se descartan
     * las entradas vacías; la integridad del alineamiento la garantiza aparte
     * RecatalogService::invalidTargets().
     *
     * @return array<string,array<int,string>>
     */
    private function collectJustifications(): array
    {
        $posted = (array) $this->params()->fromPost('justification', []);
        $out = [];
        foreach (['lrmi:teaches', 'lrmi:assesses'] as $term) {
            if (!isset($posted[$term]) || !is_array($posted[$term])) {
                continue;
            }
            foreach ($posted[$term] as $id => $text) {
                $itemId = (int) $id;
                $reason = trim(mb_substr((string) $text, 0, 200));
                if ($itemId > 0 && '' !== $reason) {
                    $out[$term][$itemId] = $reason;
                }
            }
        }
        return $out;
    }

    /**
     * Recoge del POST los cinco campos de gobernanza (RF-015) en la forma
     * `term => list<string>` que espera `GovernanceFields::normalise()`
     * (Task 1): autoría llega como lista (`governance[dcterms:creator][]`);
     * los otros cuatro, como valor único (`governance[dcterms:license]`). El
     * `(array)` cast trata ambos casos por igual — un escalar se convierte en
     * una lista de un elemento— así que `normalise()` es quien detecta, por
     * `too-many`, que alguien mandó más de un valor a un campo que no admite
     * varios.
     *
     * Solo se incluye una clave si el POST la trae: su ausencia significa «no
     * tocar este campo» para `apply()`, mientras que traerla vacía (cadena
     * vacía, o lista vacía tras filtrar blancos) significa «vaciarlo» — la
     * diferencia decide si se borra un valor ya guardado.
     *
     * @return array<string,list<string>>
     */
    private function collectGovernanceFields(): array
    {
        $posted = (array) $this->params()->fromPost('governance', []);
        $raw = [];
        foreach (GovernanceFields::all() as $term) {
            if (!array_key_exists($term, $posted)) {
                continue;
            }
            $raw[$term] = array_values(array_filter(
                array_map('strval', (array) $posted[$term]),
                static fn (string $value): bool => '' !== trim($value)
            ));
        }
        return $raw;
    }

    /**
     * Mensajes de cada transición del flujo (RF-016, ADR-0023 §2): éxito,
     * transición no permitida por el estado y permiso denegado sobre el item.
     */
    private const WORKFLOW_MESSAGES = [
        'propose' => [
            'ok' => 'Recurso educativo propuesto para revisión.', // @translate
            'invalid' => 'No se pudo proponer el recurso educativo: su estado actual no lo permite.', // @translate
            'denied' => 'No tienes permiso para proponer este recurso educativo.', // @translate
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            ResponsibleDeclaration::ERROR => 'Para proponer el recurso educativo, lee y acepta la declaración responsable.', // @translate
        ],
        'reject' => [
            'ok' => 'Propuesta rechazada.', // @translate
            'invalid' => 'No se pudo rechazar el recurso educativo: su estado actual no lo permite.', // @translate
            'denied' => 'No tienes permiso para rechazar este recurso educativo.', // @translate
        ],
        'publish' => [
            'ok' => 'Recurso educativo publicado.', // @translate
            'invalid' => 'No se pudo publicar el recurso educativo: su estado actual no lo permite.', // @translate
            'denied' => 'No tienes permiso para publicar este recurso educativo.', // @translate
        ],
        'discard' => [
            'ok' => 'Recurso educativo descartado.', // @translate
            'invalid' => 'No se pudo descartar el recurso educativo: su estado actual no lo permite.', // @translate
            'denied' => 'No tienes permiso para descartar este recurso educativo.', // @translate
        ],
        'unpublish' => [
            'ok' => 'Recurso educativo despublicado: vuelve a la cola como propuesto.', // @translate
            'invalid' => 'No se pudo despublicar el recurso educativo: su estado actual no lo permite.', // @translate
            'denied' => 'No tienes permiso para despublicar este recurso educativo.', // @translate
        ],
        'withdraw' => [
            'ok' => 'Propuesta retirada: el recurso educativo vuelve a borrador.', // @translate
            'invalid' => 'No se pudo retirar la propuesta: el recurso educativo ya no está propuesto.', // @translate
            'denied' => 'No tienes permiso para retirar esta propuesta.', // @translate
        ],
        'reopen' => [
            'ok' => 'Recurso educativo reabierto: vuelve a la cola como propuesto.', // @translate
            'invalid' => 'No se pudo reabrir el recurso educativo: su estado actual no lo permite.', // @translate
            'denied' => 'No tienes permiso para reabrir este recurso educativo.', // @translate
        ],
    ];

    /**
     * Un autor propone un REA (o lo re-propone tras un rechazo) para revisión
     * (RF-016). Quién puede pedirlo lo decide el ACL (`propose`: proponente y
     * curador, TASK-067); sobre qué item, el permiso nativo de edición, que
     * se comprueba antes de abrir el ámbito del flujo (R10).
     *
     * Las transiciones se llegan desde dos sitios con dos contratos (revisión
     * final RF-016, hallazgo 1, y extensión post-PR#38): un `<form>` HTML
     * plano de la página nativa del item (mensaje flash + redirect al item) o
     * el drawer de la vista maestra, 100% AJAX (`X-Requested-With`: JSON sin
     * redirect). La misma lógica de negocio, dos respuestas según quién llama.
     */
    public function proposeAction()
    {
        return $this->workflowTransition(
            'propose',
            false,
            function (ItemRepresentation $item, WorkflowReason $reason, string $who) {
                // R10: the native write permission (layer 1, IsolatedSites, core),
                // as the button asks it, before WorkflowService opens its scope.
                if (!$item->userIsAllowed('update')) {
                    return ['updated' => false, 'error' => ReaWritePolicy::NOT_OWNER];
                }
                // TASK-088: the version of the declaration the person accepted.
                $declaration = ResponsibleDeclaration::from($this->settings);
                if (!$declaration->accepts($this->params()->fromPost('declaration'))) {
                    return ['updated' => false, 'error' => ResponsibleDeclaration::ERROR];
                }
                return $this->workflowService->propose(
                    $item,
                    $who,
                    $declaration->record(),
                    (string) $this->params()->fromPost('reply', '')
                );
            }
        );
    }

    /** «Retirar propuesta» (ADR-0026 §8): only the REA's owner. */
    public function withdrawProposalAction()
    {
        return $this->workflowTransition(
            'withdraw',
            false,
            function (ItemRepresentation $item, WorkflowReason $reason, string $who) {
                if (!$this->isOwner($item)) {
                    return ['updated' => false, 'error' => ReaWritePolicy::NOT_OWNER];
                }
                return $this->workflowService->withdraw($item, $who);
            }
        );
    }

    /**
     * Un curador rechaza un REA propuesto, con motivo (RF-016). El motivo es
     * obligatorio (revisión final RF-016, hallazgo 3). Sale del vocabulario de
     * rechazo (TASK-039); texto libre si no hay ninguno.
     */
    public function rejectProposalAction()
    {
        return $this->workflowTransition(
            'reject',
            true,
            fn (ItemRepresentation $item, WorkflowReason $reason, string $who) => $this->workflowService
                ->reject($item, $reason, $who)
        );
    }

    /** Descartar (ADR-0023 §2): no publicable como REA; terminal, con motivo. */
    public function discardAction()
    {
        return $this->workflowTransition(
            'discard',
            true,
            fn (ItemRepresentation $item, WorkflowReason $reason, string $who) => $this->dropStoredProposal(
                (int) $item->id(),
                $this->workflowService->discard($item, $reason, $who)
            )
        );
    }

    /** «Descartar propuesta» (TASK-011): removes the stored AI proposal of one REA. */
    public function aiProposalDiscardAction()
    {
        if (!$this->getRequest()->isPost()) {
            return new JsonModel(['error' => 'method']);
        }
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            return new JsonModel(['error' => 'csrf']);
        }
        $id = (int) $this->params()->fromPost('id');
        // Same rule as re-cataloguing: who may change the REA's anchoring may drop its proposal.
        if (null !== $this->recatalogRefusal($id)) {
            return new JsonModel(['error' => 'denied']);
        }
        try {
            return new JsonModel(['removed' => $this->storedProposals->remove($id)]);
        } catch (\Throwable $e) {
            $this->logger->err('OERManager stored AI proposal discard item ' . $id . ': ' . $e->getMessage());
            return new JsonModel(['error' => 'unexpected']);
        }
    }

    /** «Despublicar» (ADR-0023 §2): Publicado → Propuesto y privado, con motivo. */
    public function unpublishAction()
    {
        return $this->workflowTransition(
            'unpublish',
            true,
            fn (ItemRepresentation $item, WorkflowReason $reason, string $who) => $this->workflowService
                ->unpublish($item, $reason->text, $who)
        );
    }

    /** Reabrir un descartado (ADR-0023 §2): vuelve a Propuesto. */
    public function reopenAction()
    {
        return $this->workflowTransition(
            'reopen',
            false,
            fn (ItemRepresentation $item, WorkflowReason $reason, string $who) => $this->workflowService
                ->reopen($item, $who)
        );
    }

    /**
     * «Confirmar y publicar» (ADR-0023 §3): si el panel trae una
     * re-catalogación pendiente (`alignment[...]`, los mismos campos que
     * `recatalog-apply`), se escribe primero con `RecatalogService::apply()`;
     * si esa escritura falla, no se publica nada. Después se relee el item y
     * se aplica el gate de integridad: `ok` estricto (ADR-0018 §4) salvo
     * `published_out_of_flow`, que es justo lo que publicar regulariza.
     *
     * Si el gate rechaza la publicación, se listan las incidencias una a una
     * (revisión final RF-016, hallazgo 1): el curador necesita saber qué
     * falta. Una re-catalogación ya escrita se queda (se deshace desde el
     * panel).
     */
    public function publishProposalAction()
    {
        $guard = $this->workflowGuard();
        if (!is_array($guard) || !isset($guard['request'])) {
            return $guard;
        }
        ['id' => $id, 'ajax' => $ajax] = $guard['request'];
        if (!$this->isGovernedRea($id)) {
            return $this->workflowNotFound($ajax);
        }
        $alignment = $this->collectAlignment();
        if ([] !== $alignment) {
            $refusal = $this->recatalogRefusal($id);
            if (null !== $refusal) {
                return $this->workflowFailure($ajax, $id, $refusal['error'], $refusal['message']);
            }
            try {
                // TASK-011: once the re-cataloguing is written the proposal is spent,
                // even if the integrity gate then refuses the publication.
                $this->dropStoredProposal($id, $this->recatalogService->apply(
                    $id,
                    $alignment,
                    $this->contributor(),
                    $this->collectJustifications()
                ));
            } catch (PermissionDeniedException $e) {
                return $this->workflowFailure($ajax, $id, 'denied', self::WORKFLOW_MESSAGES['publish']['denied']);
            } catch (\RuntimeException $e) {
                return $this->workflowFailure($ajax, $id, $e->getMessage(), sprintf(
                    'No se pudo re-catalogar: %s', // @translate
                    $e->getMessage()
                ));
            } catch (\Exception $e) {
                $this->logger->err('OERManager confirm and publish item ' . $id . ': ' . $e->getMessage());
                $message = 'Error inesperado; inténtalo de nuevo.'; // @translate
                return $this->workflowFailure($ajax, $id, 'unexpected', $message);
            }
        }
        $item = $this->workflowItem($id);
        if (null === $item) {
            return $this->workflowNotFound($ajax);
        }
        $issues = array_values(array_filter(
            $this->integrityChecker->check($item, true)->getIssues(),
            // ADR-0028: only the technical rules block; the rest are warnings.
            static fn (array $issue): bool => IntegrityPolicy::blocksPublish((string) $issue['code'])
        ));
        if ([] !== $issues) {
            if ($ajax) {
                return new JsonModel(['updated' => false, 'error' => 'integrity', 'issues' => $issues]);
            }
            foreach ($issues as $issue) {
                $this->messenger()->addError(sprintf(
                    'No se puede publicar: %s', // @translate
                    $issue['message']
                ));
            }
            return $this->redirectToItem($id);
        }
        return $this->workflowApply(
            'publish',
            $ajax,
            $id,
            fn () => $this->dropStoredProposal($id, $this->workflowService->publish($item, $this->contributor())),
            $item
        );
    }

    public const NOT_FOUND_MESSAGE = 'El recurso educativo no existe o no se puede leer.'; // @translate

    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const GOVERNANCE_UNDO_MESSAGE = 'El último cambio de este recurso educativo es de licencia o autoría: solo el equipo curador puede deshacerlo.'; // @translate

    /**
     * Esqueleto común de una transición: POST, CSRF, motivo si hace falta,
     * lectura del item y la escritura.
     *
     * @param callable(ItemRepresentation, string, string): array $apply
     */
    private function workflowTransition(string $name, bool $reasonRequired, callable $apply)
    {
        $guard = $this->workflowGuard();
        if (!is_array($guard) || !isset($guard['request'])) {
            return $guard;
        }
        ['id' => $id, 'ajax' => $ajax, 'reason' => $reason, 'detail' => $detail] = $guard['request'];
        $resolved = $this->workflowReason($name, $reasonRequired, $reason, $detail);
        if (isset($resolved['error'])) {
            $message = 'reason_invalid' === $resolved['error']
                ? 'Elige un motivo de la lista.' // @translate
                : 'Debes indicar un motivo.'; // @translate
            return $this->workflowFailure($ajax, $id, $resolved['error'], $message);
        }
        // Spec G4 (R10): a transition acts only on a governed REA; anything
        // else is answered as a missing item and never enters the workflow.
        $item = $this->isGovernedRea($id) ? $this->workflowItem($id) : null;
        if (null === $item) {
            return $this->workflowNotFound($ajax);
        }
        return $this->workflowApply(
            $name,
            $ajax,
            $id,
            fn () => $apply($item, $resolved['reason'], $this->contributor()),
            $item
        );
    }

    /**
     * TASK-039: reject and discard resolve their reason against their own
     * vocabulary (free text without one); the other transitions keep a free
     * reason, required only where it was.
     *
     * @return array{reason: WorkflowReason}|array{error: string}
     */
    private function workflowReason(string $name, bool $required, string $reason, string $detail): array
    {
        if (in_array($name, [ReasonVocabularies::REJECT, ReasonVocabularies::DISCARD], true)) {
            return $this->reasonVocabularies->resolve($name, $reason, $detail);
        }
        $literal = WorkflowReason::literal($reason);
        return $required && '' === $literal->text ? ['error' => 'reason_required'] : ['reason' => $literal];
    }

    /**
     * POST and CSRF. Returns `['request' => [id, ajax, reason, detail]]`, raw,
     * or the error response (redirect or JsonModel), which the caller returns
     * as is. The reason is checked by workflowReason().
     *
     * @return array{request: array{id:int, ajax:bool, reason:string, detail:string}}|mixed
     */
    private function workflowGuard()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/oer-manager');
        }
        $ajax = (bool) $this->getRequest()->isXmlHttpRequest();
        $id = (int) $this->params()->fromPost('id');
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            $message = 'Token de seguridad inválido. Vuelve a intentarlo.'; // @translate
            return $this->workflowFailure($ajax, $id, 'csrf', $message);
        }
        return ['request' => [
            'id' => $id,
            'ajax' => $ajax,
            'reason' => (string) $this->params()->fromPost('reason', ''),
            'detail' => (string) $this->params()->fromPost('detail', ''),
        ]];
    }

    private function isGovernedRea(int $id): bool
    {
        return $this->reaStateReader->item($id)->governed($this->reaSite->governingSiteId());
    }

    private function workflowItem(int $id): ?ItemRepresentation
    {
        try {
            return $this->api()->read('items', $id)->getContent();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Not to the master view: a proposer has no privilege there (TASK-067),
     * so the admin dashboard is the one page every user can land on.
     */
    private function workflowNotFound(bool $ajax)
    {
        $message = self::NOT_FOUND_MESSAGE;
        if ($ajax) {
            return new JsonModel(['updated' => false, 'error' => 'not_found', 'message' => $message]);
        }
        $this->messenger()->addError($message);
        return $this->redirect()->toRoute('admin');
    }

    /** @param callable(): array $write */
    private function workflowApply(string $name, bool $ajax, int $id, callable $write, ItemRepresentation $item)
    {
        $messages = self::WORKFLOW_MESSAGES[$name];
        // Read before the write: the representation follows its entity.
        $before = $this->queueOf($item);
        try {
            $result = $write();
        } catch (PermissionDeniedException $e) {
            return $this->workflowFailure($ajax, $id, 'denied', $messages['denied']);
        } catch (MissingRequiredFieldsException $e) {
            return $this->workflowFailure($ajax, $id, MissingRequiredFieldsException::CODE, $e->getMessage());
        }
        $ok = (bool) ($result['updated'] ?? false);
        if (ReaWritePolicy::NOT_OWNER === ($result['error'] ?? null)) {
            $this->getResponse()->setStatusCode(403);
            return $this->workflowFailure(
                $ajax,
                $id,
                ReaWritePolicy::NOT_OWNER,
                ReaWritePolicy::message(ReaWritePolicy::NOT_OWNER)
            );
        }
        $refusal = $messages[$result['error'] ?? ''] ?? $messages['invalid'];
        if ($ok) {
            $this->notifier?->notify($name, $id, (int) $this->identity()?->getId() ?: null);
        }
        if ($ajax) {
            if ($ok) {
                // TASK-070: the counts follow what really happened. It drops
                // only when the REA left the queue (a public REA rejected stays
                // in it, a private draft discarded was never in it) and rises
                // when «Reabrir» or «Despublicar» brings it back.
                $after = $this->workflowItem($id);
                if (null !== $after) {
                    // TASK-106: which of the two queues it left and which it entered.
                    $queue = $this->queueOf($after);
                    $result['leftQueue'] = $before === $queue ? null : $before;
                    $result['enteredQueue'] = $before === $queue ? null : $queue;
                }
            }
            return new JsonModel($result + ['message' => $ok ? $messages['ok'] : $refusal]);
        }
        if ($ok) {
            $this->messenger()->addSuccess($messages['ok']);
        } else {
            $this->messenger()->addError($refusal);
        }
        // TASK-099: the list's own form goes back to the list.
        if ('my-proposals' === $this->params()->fromPost('back')) {
            return $this->redirect()->toRoute('admin/oer-manager', ['action' => 'my-proposals']);
        }
        return $this->redirectToItem($id);
    }

    /**
     * The queue the REA waits in, by the same rule as the navigation counts
     * (`QueueCounter`, `IdConstraints::queueBranches()`), or null.
     */
    private function queueOf(ItemRepresentation $item): ?string
    {
        $status = $this->workflowService->statusOf($item);
        return WorkflowStatus::inQueue($status, (bool) $item->isPublic())
            ? (WorkflowStatus::PROPOSED === $status ? 'proposed' : 'out_of_flow')
            : null;
    }

    /** TASK-102: the panel shows the message, which names the fields. */
    private function missingRequired(MissingRequiredFieldsException $e): JsonModel
    {
        return new JsonModel([
            'updated' => false,
            'error' => MissingRequiredFieldsException::CODE,
            'message' => $e->getMessage(),
        ]);
    }

    private function workflowFailure(bool $ajax, int $id, string $error, string $message)
    {
        if ($ajax) {
            return new JsonModel(['updated' => false, 'error' => $error, 'message' => $message]);
        }
        $this->messenger()->addError($message);
        return $this->redirectToItem($id);
    }

    /** Name recorded in the annotations of a write (ADR-0002). */
    private function contributor(): string
    {
        $identity = $this->identity();
        return $identity ? (string) $identity->getName() : 'unknown';
    }

    /**
     * Redirect a la página nativa de detalle del item (`admin/id`, verificado
     * contra el core real: `AbstractResourceRepresentation::adminUrl()` y el
     * "Edit item" de `application/view/omeka/admin/item/show.phtml` usan
     * exactamente esta ruta). `controller => 'item'` es el alias que devuelve
     * `ItemRepresentation::getControllerName()`, no el FQCN del controlador.
     */
    private function redirectToItem(int $id)
    {
        return $this->redirect()->toRoute('admin/id', [
            'controller' => 'item',
            'action' => 'show',
            'id' => $id,
        ]);
    }
}
