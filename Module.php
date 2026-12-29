<?php

namespace OERManager;

use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\ModuleManager\Feature\InitProviderInterface;
use Laminas\ModuleManager\ModuleManagerInterface;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Module\AbstractModule;

/**
 * Módulo OERManager: gestión de un catálogo de Recursos Educativos Abiertos
 * (items lrmi:LearningResource). Vista maestra (TASK-003), integridad
 * (TASK-005) y re-catalogador curricular/tags (TASK-004).
 */
class Module extends AbstractModule implements InitProviderInterface
{
    /**
     * Registra el autoloader de las dependencias propias del módulo
     * (smalot/pdfparser, TASK-010).
     *
     * Omeka NO autocarga el `vendor/` de un módulo y el core no trae pdfparser:
     * sin esto la clase no existe en runtime, `ContentExtractor::parsePdf()`
     * captura el Error y marca TODO PDF como `pdf_unreadable` en silencio
     * (defecto hallado en la verificación en contenedor de TASK-019/022,
     * 2026-07-22). Los tests del host no lo detectaban porque `test/phpunit.xml`
     * bootstrapea `vendor/autoload.php` directamente.
     *
     * `Omeka\Module\AbstractModule` solo implementa `ConfigProviderInterface`, y
     * el `InitTrigger` de Laminas solo invoca `init()` sobre un
     * `InitProviderInterface`: por eso la interfaz se declara explícitamente.
     *
     * El guard mantiene el módulo cargable si se distribuye sin `vendor/`
     * (`composer.json` §archive.exclude): la extracción de PDF se degrada, pero
     * el módulo no revienta.
     */
    public function init(ModuleManagerInterface $manager): void
    {
        if (file_exists(__DIR__ . '/vendor/autoload.php')) {
            require_once __DIR__ . '/vendor/autoload.php';
        }
    }

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    /**
     * ACL (NFR-003, TASK-067/ADR-0023 §1). Se concede **por privilegio**,
     * nunca por controlador, y solo a los roles `rea_proponente` y
     * `rea_curador` (más `global_admin`, al que el core ya concede todo). La
     * matriz entera vive en `Permissions\ReaAcl` y la fija `ReaAclTest`.
     *
     * Hasta TASK-067 la curación se concedía a `editor`/`site_admin`/`reviewer`
     * y proponer también a `author`; por herencia, un `site_editor` de
     * IsolatedSites recibía todo, incluida la propuesta IA de pago. En la
     * mediateca compartida eso son ~1 200 editores de centro.
     *
     * Orden de carga: los roles REA heredan de `site_editor`, que IsolatedSites
     * añade en su propio onBootstrap(). El core ordena los módulos por id con
     * `ksort()` (`Module\Manager::sortModules()`), así que IsolatedSites arranca
     * antes; sin IsolatedSites se usan los padres de respaldo (ReaAcl).
     */
    public function onBootstrap(MvcEvent $event): void
    {
        parent::onBootstrap($event);
        $services = $this->getServiceLocator();
        Permissions\ReaAcl::register(
            $services->get('Omeka\Acl'),
            $services->get(Permissions\ReaWriteAssertion::class)
        );
        // «Cola (N)» (TASK-067): labelled just before rendering, once the
        // route is known. Jobs and the host tests have no application here.
        $application = method_exists($event, 'getApplication') ? $event->getApplication() : null;
        if ($application) {
            $application->getEventManager()->attach(MvcEvent::EVENT_RENDER, [$this, 'labelQueue'], 100);
            // TASK-107: just before the core checks the permission (priority 1000).
            $application->getEventManager()->attach(MvcEvent::EVENT_DISPATCH, [$this, 'sendProposerHome'], 1001);
        }
    }

    /**
     * A proposer who asks for the master view gets their own list, not an
     * error page (TASK-107). Nothing opens: the privilege stays refused.
     */
    public function sendProposerHome(MvcEvent $event): mixed
    {
        $match = $event->getRouteMatch();
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        $mistaken = $match && Listener\ProposerEntry::isMistakenMasterView(
            $match->getMatchedRouteName(),
            $match->getParam('action'),
            static fn (string $privilege): bool => $acl->userIsAllowed(
                Controller\Admin\IndexController::class,
                $privilege
            )
        );
        if (!$mistaken) {
            return null;
        }
        $response = $event->getResponse();
        $response->getHeaders()->addHeaderLine('Location', $this->myResourcesUrl());
        $response->setStatusCode(302);
        return $response;
    }

    /** `user.login` of the core and `cas.user.login` of CAS, before either reads the target (TASK-107). */
    public function chooseLoginTarget(object $event): void
    {
        $user = $event->getTarget();
        if (!is_object($user) || !method_exists($user, 'getRole')) {
            return;
        }
        $url = $this->getServiceLocator()->get('ViewHelperManager')->get('url');
        $session = \Laminas\Session\Container::getDefaultManager()->getStorage();
        if (
            Listener\ProposerEntry::replacesTarget(
                $user->getRole(),
                $session->offsetGet('redirect_url'),
                $url('admin')
            )
        ) {
            $session->offsetSet('redirect_url', $this->myResourcesUrl());
        }
    }

    private function myResourcesUrl(): string
    {
        $url = $this->getServiceLocator()->get('ViewHelperManager')->get('url');
        return $url('admin/oer-manager', ['action' => 'my-proposals']);
    }

    /**
     * Puts the size of each queue in the curator's two navigation entries
     * (ADR-0023 §3, TASK-106): admin pages only, not AJAX, and only for users who hold
     * the master view, so nobody else pays the two COUNT queries.
     */
    public function labelQueue(MvcEvent $event): void
    {
        $routeMatch = $event->getRouteMatch();
        if (!$routeMatch || !$routeMatch->getParam('__ADMIN__')) {
            return;
        }
        $request = $event->getRequest();
        if (method_exists($request, 'isXmlHttpRequest') && $request->isXmlHttpRequest()) {
            return;
        }
        $services = $this->getServiceLocator();
        if (!$services->get('Omeka\Acl')->userIsAllowed(Controller\Admin\IndexController::class, 'index')) {
            return;
        }
        $navigation = $services->get('Laminas\Navigation\AdminModule');
        if (!$navigation->findOneBy('id', 'oer-queue')) {
            return;
        }
        $labels = [
            'proposed' => ['oer-queue', 'Propuestas pendientes (%d)'], // @translate
            'out_of_flow' => ['oer-out-of-flow', 'Públicos sin publicar (%d)'], // @translate
        ];
        $counts = $services->get(Service\Workflow\QueueCounter::class)->counts();
        foreach ($labels as $queue => [$id, $label]) {
            $navigation->findOneBy('id', $id)?->setLabel(
                sprintf($services->get('MvcTranslator')->translate($label), $counts[$queue])
            );
        }
    }

    public function install(ServiceLocatorInterface $serviceLocator)
    {
        // Sin tablas Doctrine propias (NFR-002): no hay nada que crear.
        // Los datos del módulo viven como valores RDF y settings nativos.
    }

    /**
     * Sin tablas propias (NFR-002). Los usuarios con un rol REA vuelven al rol
     * padre (ADR-0023 §1.6): sin el módulo la ACL ya no conoce `rea_*` y
     * Laminas lanzaría una excepción en cada petición suya. Los valores
     * `curation:status`/`curation:note` se quedan: son RDF nativo.
     */
    public function uninstall(ServiceLocatorInterface $serviceLocator)
    {
        $acl = $serviceLocator->get('Omeka\Acl');
        $connection = $serviceLocator->get('Omeka\Connection');
        // TASK-107: without the role, that permission would let them edit the curriculum (ADR-0039).
        $settings = $serviceLocator->get('Omeka\Settings');
        Listener\ReaTeamAccess::closeCurriculumForTeam(
            $connection,
            Service\GovernanceSettings::parseId($settings->get(Service\Curriculum\CurriculumSite::SETTING)),
            Service\GovernanceSettings::parseId($settings->get(Service\ReaSite::SETTING))
        );
        $targets = Permissions\ReaAcl::uninstallTargets($acl->hasRole(Permissions\ReaAcl::SITE_EDITOR));
        foreach ($targets as $role => $target) {
            $connection->executeStatement('UPDATE user SET role = ? WHERE role = ?', [$target, $role]);
        }
    }

    public function upgrade($oldVersion, $newVersion, ServiceLocatorInterface $serviceLocator)
    {
        // Sin migraciones de esquema (NFR-002). TASK-064 (ADR-0022): fuera los
        // ajustes del grafo de ADR-0009; la clase cur: fija la dimensión. Borrar
        // un ajuste que no existe no hace nada, así que se repite sin daño.
        $settings = $serviceLocator->get('Omeka\Settings');
        foreach (Service\ConfigPayload::LEGACY_SETTINGS as $legacy) {
            $settings->delete($legacy);
        }
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        // TASK-107 (ADR-0047): the REA role brings the site permissions it needs.
        $access = fn (): Listener\ReaTeamAccess => $this->getServiceLocator()->get(Listener\ReaTeamAccess::class);
        $users = 'Omeka\Api\Adapter\UserAdapter';
        $sharedEventManager->attach($users, 'api.hydrate.post', fn ($event) => $access()->afterHydrate($event));
        $sharedEventManager->attach($users, 'api.create.post', fn ($event) => $access()->afterSave($event));
        $sharedEventManager->attach($users, 'api.update.post', fn ($event) => $access()->afterSave($event));
        foreach (['user.login', 'cas.user.login'] as $login) {
            $sharedEventManager->attach('*', $login, [$this, 'chooseLoginTarget']);
        }
        // Integridad RDF (TASK-005, RF-006): valida y registra issues tras guardar un item.
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.create.post',
            [$this, 'handleItemPostSave']
        );
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.update.post',
            [$this, 'handleItemPostSave']
        );
        // ADR-0026 layer 3: visibility, media, class, site and owner of a REA,
        // on the hydrated entity. Before guardWorkflowValues.
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.hydrate.post',
            fn ($event) => $this->getServiceLocator()->get(Listener\ReaWriteGuard::class)->afterHydrateItem($event)
        );
        // `oermanager_governed=1`: the governed-REA definition in item searches (spec §10).
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.search.query',
            fn ($event) => $this->getServiceLocator()->get(Listener\GovernedSearch::class)->onSearchQuery($event)
        );
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\MediaAdapter',
            'api.hydrate.post',
            fn ($event) => $this->getServiceLocator()->get(Listener\ReaWriteGuard::class)->afterHydrateMedia($event)
        );
        // Security review of TASK-067: curation:status/curation:note of a REA
        // change only through WorkflowService or by global_admin. hydrate.post
        // sees the hydrated values; the database still holds the old ones, and
        // an error here makes the core refresh the entity and refuse the write
        // (create, update, batch update, API and native form alike).
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.hydrate.post',
            [$this, 'guardWorkflowValues']
        );
        // TASK-076: the stage subject derived from schema:about, on the
        // hydrated entity so every save path (batch append/remove/clear
        // included) derives from the final values, in the same flush.
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.hydrate.post',
            [$this, 'deriveSubject']
        );
        // TASK-085: the REA seal derived from licence, creator and rights
        // holder, on the same hydrated entity and in the same flush.
        $sharedEventManager->attach(
            'Omeka\Api\Adapter\ItemAdapter',
            'api.hydrate.post',
            [$this, 'deriveSeal']
        );
        // ADR-0026 layer 2: the write policy for every role, before hydration
        // (original state) and before deletion.
        foreach (['Omeka\Api\Adapter\ItemAdapter', 'Omeka\Api\Adapter\MediaAdapter'] as $adapter) {
            $sharedEventManager->attach($adapter, 'api.hydrate.pre', fn ($event) => $this->getServiceLocator()
                ->get(Listener\ReaWriteGate::class)->beforeHydrate($event));
            $sharedEventManager->attach($adapter, 'api.delete.pre', fn ($event) => $this->getServiceLocator()
                ->get(Listener\ReaWriteGate::class)->beforeDelete($event));
        }
        // Columnas y orden por defecto de la vista maestra, configurables por
        // cada curador desde su perfil (TASK-028). Se usa la clave propia
        // `oer_items`: compartir la de `items` haría que configurar esta tabla
        // cambiase el browse nativo del admin, y al revés.
        $sharedEventManager->attach(
            \Omeka\Form\UserForm::class,
            'form.add_elements',
            [$this, 'addBrowseConfigElements']
        );
        // Chips de filtros activos (TASK-028, D-5): el helper nativo solo conoce
        // los parámetros del core, así que el módulo añade los suyos por el
        // evento que expone. El identificador es el `controller` del routeMatch
        // (cfr. View\Helper\Trigger), es decir NUESTRO controlador.
        $sharedEventManager->attach(
            Controller\Admin\IndexController::class,
            'view.search.filters',
            [$this, 'addSearchFilters']
        );
        // Botón de propuesta/rechazo/publicación en la página nativa del item
        // (RF-016, ADR-0018). Hook verificado contra el core real: dispara
        // dentro de #page-actions, junto al botón "Edit item" nativo.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.show.page_actions',
            [$this, 'addWorkflowActions']
        );
        // Task 10 (ADR-0026 §6.4): the native admin explains why a REA cannot
        // be edited or made public by hand. Events verified in spec §17.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.show.page_actions',
            [$this, 'addGovernedNotice'],
            -10
        );
        foreach (['view.add.before', 'view.edit.before'] as $eventName) {
            $sharedEventManager->attach('Omeka\Controller\Admin\Item', $eventName, [$this, 'lockGovernedVisibility']);
            // TASK-085: derived values (seal, stage subject) are read only on the form.
            $sharedEventManager->attach('Omeka\Controller\Admin\Item', $eventName, [$this, 'lockDerivedFields']);
        }
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Media',
            'view.edit.before',
            [$this, 'lockGovernedVisibility']
        );
        $sharedEventManager->attach('Omeka\Controller\Admin\Item', 'view.batch_edit.before', [$this, 'addBatchNotice']);
        // TASK-112 (ADR-0051): the public page of a REA counts its uses, when it is turned on.
        $sharedEventManager->attach('Omeka\Controller\Site\Item', 'view.show.after', [$this, 'addUsageMark']);
    }

    public function addUsageMark(Event $event): void
    {
        $services = $this->getServiceLocator();
        $view = $event->getTarget();
        $id = (int) $view->item?->id();
        $user = $services->get('Omeka\AuthenticationService')->getIdentity();
        if (!$services->get(Service\Usage\UsageCounter::class)->counts($id, $user)) {
            return;
        }
        $view->headScript()->appendFile($view->assetUrl('js/usage.js', 'OERManager'), 'module');
        printf(
            '<span hidden data-oer-usage="%s" data-oer-usage-id="%d"></span>',
            $view->escapeHtmlAttr($view->url(Controller\Site\UsageController::ROUTE)),
            $id
        );
    }

    private function governedActor(): Service\Workflow\Actor
    {
        return Service\Workflow\Actor::resolver($this->getServiceLocator()->get('Omeka\AuthenticationService'))();
    }

    private function isGovernedItem(int $itemId): bool
    {
        $services = $this->getServiceLocator();
        return $services->get(Service\Workflow\ReaStateReader::class)->item($itemId)
            ->governed($services->get(Service\ReaSite::class)->governingSiteId());
    }

    private function governedNote(string $text): string
    {
        return '<p class="oer-governed-note">' . $text . '</p>';
    }

    /**
     * Item show page: a role with no place in the workflow learns why the
     * edit button does nothing for a governed REA.
     */
    public function addGovernedNotice(Event $event): void
    {
        $item = $event->getParam('resource');
        if (!$item instanceof ItemRepresentation || !$this->isGovernedItem((int) $item->id())) {
            return;
        }
        if (Service\Workflow\Actor::OTHER !== $this->governedActor()->kind) {
            return;
        }
        $view = $event->getTarget();
        echo $this->governedNote($view->escapeHtml(
            $view->translate(Service\Workflow\ReaWritePolicy::message(Service\Workflow\ReaWritePolicy::ROLE))
        ));
    }

    /**
     * Item add/edit and media edit forms: the visibility toggle of a governed
     * REA is locked for everyone but global_admin. On add, only when the
     * request names the REA template (the server normalises the rest).
     */
    public function lockGovernedVisibility(Event $event): void
    {
        if (Service\Workflow\Actor::ADMIN === $this->governedActor()->kind) {
            return;
        }
        $view = $event->getTarget();
        $item = $view->item;
        $media = $view->media;
        if (null === $item && null !== $media) {
            $item = $media->item();
        }
        $isAdd = null === $item;
        if ($isAdd) {
            $services = $this->getServiceLocator();
            $templateId = Service\GovernanceSettings::parseId(
                $services->get('Omeka\Settings')->get(Service\GovernanceSettings::REA_TEMPLATE_ID)
            );
            $asked = Service\GovernanceSettings::parseId(
                $services->get('Request')->getQuery('resource_template_id')
            );
            if (null === $templateId || $asked !== $templateId) {
                return;
            }
        } elseif (!$this->isGovernedItem((int) $item->id())) {
            return;
        }
        $view->headScript()->appendFile($view->assetUrl('js/governed-lock.js', 'OERManager'), 'module');
        if ($isAdd) {
            // Spec §6.1: every new REA is born private.
            echo $this->governedNote($view->escapeHtml(
                $view->translate('Los recursos educativos se crean privados; se publican al curarlos.') // @translate
            ));
        }
    }

    /**
     * TASK-085: item add/edit form. For everyone, global_admin included: no
     * one may set a derived value by hand, the module rewrites it on every
     * save. The script locks the fields only while the form's class is
     * lrmi:LearningResource, so the class can change on the form itself.
     */
    public function lockDerivedFields(Event $event): void
    {
        $view = $event->getTarget();
        $view->headScript()->appendFile($view->assetUrl('js/derived-lock.js', 'OERManager'), 'module');
    }

    /** Batch edit form: governed REA of the selection are skipped and logged. */
    public function addBatchNotice(Event $event): void
    {
        $view = $event->getTarget();
        $resources = (array) $view->resources;
        if ([] !== $resources) {
            $governed = false;
            foreach ($resources as $resource) {
                if ($this->isGovernedItem((int) $resource->id())) {
                    $governed = true;
                    break;
                }
            }
        } else {
            // «All»: the selection is a query; it may still include REA unless it filters them out.
            $governed = $this->queryMayIncludeLearningResources((array) $view->query);
        }
        if (!$governed) {
            return;
        }
        // R10: the admin is never refused; a curator loses only the visibility
        // and owner changes of the REA; everyone else loses the REA.
        $kind = $this->governedActor()->kind;
        if (Service\Workflow\Actor::ADMIN === $kind) {
            return;
        }
        if (Service\Workflow\Actor::CURATOR === $kind) {
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            $note = 'Los cambios de visibilidad o propietario de los recursos educativos de la selección se omitirán.'; // @translate
        } else {
            // @translate
            $note = 'Los recursos educativos de la selección siguen el flujo de curación: '
                . 'se omitirán y quedarán en el registro del trabajo.';
        }
        echo $this->governedNote($view->escapeHtml($view->translate($note)));
    }

    private function queryMayIncludeLearningResources(array $query): bool
    {
        $classIds = array_filter((array) ($query['resource_class_id'] ?? []), static fn ($id) => '' !== (string) $id);
        if ([] === $classIds) {
            return true;
        }
        $found = $this->getServiceLocator()->get('Omeka\ApiManager')
            ->search('resource_classes', ['term' => Service\MasterViewQuery::LEARNING_RESOURCE_CLASS_TERM])
            ->getContent();
        return $found && in_array((string) $found[0]->id(), array_map('strval', $classIds), true);
    }

    /**
     * Etiqueta de cada filtro propio de la vista maestra. La usa el listener de
     * chips y el partial que los pinta, para saber qué parámetro quita cada uno.
     */
    public const SEARCH_FILTER_LABELS = [
        'title' => 'Título', // @translate
        'visibility' => 'Visibilidad', // @translate
        'alignment' => 'Anclaje', // @translate
        'stage' => 'Curso', // @translate
        'subject' => 'Materia', // @translate
        'project' => 'Proyecto', // @translate
        'axis' => 'Eje temático', // @translate
        'resource_type' => 'Tipo de recurso', // @translate
        'licence' => 'Licencia', // @translate
        'proposed' => 'Propuesta', // @translate
        'status' => 'Estado', // @translate
        'age' => 'Antigüedad', // @translate
        'ai_proposal' => 'Propuesta IA', // @translate
        'seal' => 'Sello REA', // @translate
    ];

    /** Filtros cuyo valor es el id de un item-término: se muestra su título. */
    private const RESOURCE_FILTERS = ['stage', 'subject', 'project', 'axis'];

    /** Valores codificados que no se pueden enseñar en crudo. */
    public const FILTER_VALUE_LABELS = [
        'visibility' => ['public' => 'Público', 'private' => 'Privado'], // @translate
        'alignment' => [
            'complete' => 'Completo', // @translate
            'partial' => 'Parcial', // @translate
            'none' => 'Sin alinear', // @translate
        ],
        'proposed' => ['1' => 'Sí'], // @translate
        'ai_proposal' => ['ready' => 'Lista', 'none' => 'Sin propuesta'], // @translate
        // TASK-085: MasterViewQuery::SEAL_FILTERS.
        'seal' => ['yes' => 'Con sello', 'no' => 'Sin sello'], // @translate
        'status' => [
            'queue' => 'En cola', // @translate
            'draft' => 'Borrador', // @translate
            'proposed' => 'Propuesto', // @translate
            'rejected' => 'Rechazado', // @translate
            'discarded' => 'Descartado', // @translate
            'published' => 'Publicado', // @translate
            'out_of_flow' => 'Público sin publicar', // @translate
            'active' => 'Todos menos los descartados', // @translate
        ],
    ];

    /**
     * Etiquetas de los filtros «sin X» de gobernanza (`missing[]`), mismo orden
     * que el formulario avanzado (search.phtml). No viven en SEARCH_FILTER_LABELS
     * porque ese mapa alimenta un bucle que hace `(string) $query[$key]`, y
     * `missing` es un array: entraría como "Array to string conversion".
     */
    public const MISSING_GROUP_LABEL = 'Gobernanza'; // @translate

    public const MISSING_FILTER_LABELS = [
        'licence' => 'Sin licencia', // @translate
        'description' => 'Sin descripción', // @translate
        'title' => 'Sin título', // @translate
        'resource_type' => 'Sin tipo de recurso', // @translate
        'course' => 'Sin curso', // @translate
        'subject' => 'Sin materia', // @translate
        'knowledge' => 'Sin saberes', // @translate
        'criteria' => 'Sin criterios de evaluación', // @translate
        'required' => 'Sin campo obligatorio', // @translate
    ];

    /**
     * Etiquetas del filtro computado `integrity` (ComputedPredicates::INTEGRITY).
     * Fuera de SEARCH_FILTER_LABELS porque no viaja como property de la API: es
     * un predicado evaluado en el controlador sobre IntegrityChecker::check().
     */
    public const INTEGRITY_GROUP_LABEL = 'Integridad'; // @translate

    public const INTEGRITY_FILTER_LABELS = [
        'ok' => 'Ficha completa', // @translate
        'warning' => 'Con incidencias', // @translate
    ];

    /**
     * Añade los filtros del módulo a los chips de búsqueda activa (D-5).
     *
     * Los filtros curriculares llevan el id del item-término, que al curador no
     * le dice nada: se resuelve su título por API. Si el término ya no existe se
     * cae al id, que al menos identifica lo que se está filtrando.
     */
    public function addSearchFilters(Event $event): void
    {
        $filters = $event->getParam('filters');
        $query = $event->getParam('query', []);
        $api = $this->getServiceLocator()->get('Omeka\ApiManager');

        foreach (self::SEARCH_FILTER_LABELS as $key => $label) {
            // A single-valued filter sent as an array (`age[]=7`) is ignored
            // by the search, so it gets no chip either.
            if (!is_scalar($query[$key] ?? '')) {
                continue;
            }
            $value = (string) ($query[$key] ?? '');
            if ('' === $value) {
                continue;
            }
            // TASK-011, TASK-085: an unknown value filters nothing, so it gets no chip.
            if (in_array($key, ['ai_proposal', 'seal'], true) && !isset(self::FILTER_VALUE_LABELS[$key][$value])) {
                continue;
            }
            if ('age' === $key) {
                // TASK-070: only the ages MasterViewQuery applies, with the
                // advanced search's own label; any other value filters nothing.
                if (!ctype_digit($value) || !in_array((int) $value, Service\MasterViewQuery::AGE_DAYS, true)) {
                    continue;
                }
                $value = sprintf(
                    $this->getServiceLocator()->get('MvcTranslator')->translate('Creado hace más de %d días'),
                    (int) $value
                );
            } elseif (isset(self::FILTER_VALUE_LABELS[$key][$value])) {
                $value = self::FILTER_VALUE_LABELS[$key][$value];
            } elseif ('licence' === $key) {
                // TASK-096: the advanced search sends the URI; the chip shows its label.
                $vocab = $this->getServiceLocator()->get('OERManager\Service\Governance\VocabEntries\Licence');
                $value = (new Service\ConfigChoices($api, $vocab))->licences()[$value] ?? $value;
            } elseif (in_array($key, self::RESOURCE_FILTERS, true)) {
                try {
                    $value = (string) $api->read('items', (int) $value)->getContent()->displayTitle();
                } catch (\Exception $e) {
                    // El término ya no existe: se deja el id.
                }
            }
            $filters[$label][] = $value;
        }

        // `missing[]` es un array: rama propia, un chip (valor) por cada clave
        // marcada, agrupado bajo la misma etiqueta que la sección "Gobernanza"
        // del formulario avanzado.
        foreach ((array) ($query['missing'] ?? []) as $missingKey) {
            if (!is_string($missingKey) || !isset(self::MISSING_FILTER_LABELS[$missingKey])) {
                continue;
            }
            // TASK-070: without a readable REA template the filter does
            // nothing, so a chip would make the list look filtered.
            if (
                Service\IdConstraints::MISSING_REQUIRED === $missingKey
                && !$this->getServiceLocator()->get(Service\IdConstraintResolver::class)->hasRequiredFields()
            ) {
                continue;
            }
            $filters[self::MISSING_GROUP_LABEL][] = self::MISSING_FILTER_LABELS[$missingKey];
        }

        // `integrity` es escalar pero, igual que `missing`, no viaja como
        // property de la API (ver INTEGRITY_FILTER_LABELS): rama propia.
        $integrityValue = (string) ($query['integrity'] ?? '');
        if (isset(self::INTEGRITY_FILTER_LABELS[$integrityValue])) {
            $filters[self::INTEGRITY_GROUP_LABEL][] = self::INTEGRITY_FILTER_LABELS[$integrityValue];
        }

        $event->setParam('filters', $filters);
    }

    /**
     * Insignia de estado (RF-017) y botón de propuesta/rechazo/publicación
     * (RF-016). Solo se pinta para REA gobernados (spec G4) — el flujo
     * no aplica a nada más.
     * `view.show.page_actions` no captura el retorno del listener (ver la
     * nota de Task 5 del plan): hay que hacer `echo` directamente.
     */
    public function addWorkflowActions(Event $event): void
    {
        $item = $event->getParam('resource');
        if (!$item instanceof ItemRepresentation) {
            return;
        }
        // Spec G4 (R10): only a governed REA has a workflow; an LR item of
        // another site of the shared mediateca keeps the native page.
        if (!$this->isGovernedItem((int) $item->id())) {
            return;
        }

        $services = $this->getServiceLocator();
        /** @var Service\Workflow\WorkflowService $workflowService */
        $workflowService = $services->get(Service\Workflow\WorkflowService::class);
        $status = $workflowService->statusOf($item);

        /** @var \Omeka\Permissions\Acl $acl */
        $acl = $services->get('Omeka\Acl');
        $index = Controller\Admin\IndexController::class;

        // TASK-067: cada botón exige el privilegio de SU acción y que el
        // estado lo permita (WorkflowStatus::available). Antes «es curador»
        // era `view-all`, que `site_editor` hereda de `editor`: un proponente
        // habría visto los botones del curador. Proponer exige además poder
        // editar ESTE item (permiso nativo, IsolatedSites incluido).
        $buttons = Service\Workflow\WorkflowStatus::available(
            $status,
            (bool) $item->isPublic(),
            static fn (string $privilege): bool => (bool) $acl->userIsAllowed($index, $privilege)
        );
        $buttons['canPropose'] = $buttons['canPropose'] && $item->userIsAllowed('update');
        // ADR-0044: after a rejection the proposer may answer the curator.
        $buttons['canReply'] = $buttons['canPropose'] && Service\Workflow\WorkflowStatus::REJECTED === $status;
        if ($buttons['canWithdraw']) {
            // ADR-0026 §8: only the owner takes their proposal back.
            $identity = $services->get('Omeka\AuthenticationService')->getIdentity();
            $buttons['canWithdraw'] = null !== $identity && $item->owner()
                && (int) $item->owner()->id() === (int) $identity->getId();
        }

        /** @var \Laminas\View\Renderer\PhpRenderer $view */
        $view = $event->getTarget();

        // Insignia Propuesto/Rechazado (RF-017, TASK-044). Va antes del
        // corte por permisos: el autor de un REA ya propuesto no tiene
        // ninguna acción, y es justo quien tiene que ver que espera
        // validación. La vista maestra está cerrada a `author`; esta página
        // es la suya.
        // pageBadge(): también nombra «Público sin publicar», el estado
        // que explica por qué el curador ve sus botones (rediseño 2026-11-18).
        $badge = Service\Workflow\WorkflowStatus::pageBadge($status, (bool) $item->isPublic());
        if (null !== $badge) {
            $view->headLink()->appendStylesheet($view->assetUrl('css/oer-workflow-badge.css', 'OERManager'));
            echo $view->partial('oer-manager/common/workflow-badge', ['badge' => $badge]);
        }

        // ADR-0041: the same seal as in the lists and the drawer.
        if (Service\Seal\ReaSealState::stored($item)) {
            $view->headLink()->appendStylesheet($view->assetUrl('css/oer-workflow-badge.css', 'OERManager'));
            echo $view->partial('oer-manager/common/rea-seal-icon');
        }

        // ADR-0037 §6: the proposer reads the curator's warning here, with or without actions.
        $warning = $item->value(Service\Governance\GovernanceFields::ACCESSIBILITY);
        if ($warning) {
            $view->headLink()->appendStylesheet($view->assetUrl('css/oer-workflow-badge.css', 'OERManager'));
            echo $view->partial('oer-manager/common/accessibility-warning', ['text' => (string) $warning->value()]);
        }

        if (!in_array(true, $buttons, true)) {
            return;
        }

        $csrf = new \Laminas\Validator\Csrf([
            'name' => Controller\Admin\IndexController::CSRF_NAME,
            'salt' => Controller\Admin\IndexController::CSRF_SALT,
            'timeout' => 3600,
        ]);

        $view->headLink()->appendStylesheet($view->assetUrl('css/oer-workflow-actions.css', 'OERManager'));
        $view->headScript()->appendFile($view->assetUrl('js/workflow-actions.js', 'OERManager'));
        // TASK-039: the reasons each form offers (null = free text).
        $reasons = $services->get(Service\Workflow\ReasonVocabularies::class);
        echo $view->partial('oer-manager/common/workflow-actions', $buttons + [
            'rejectReasons' => $reasons->terms(Service\Workflow\ReasonVocabularies::REJECT),
            'discardReasons' => $reasons->terms(Service\Workflow\ReasonVocabularies::DISCARD),
            'declaration' => Service\Workflow\ResponsibleDeclaration::from($services->get('Omeka\Settings'))->forForm(),
            'itemId' => (int) $item->id(),
            'csrf' => $csrf->getHash(),
            'proposeUrl' => $view->url('admin/oer-manager', ['action' => 'propose']),
            'rejectUrl' => $view->url('admin/oer-manager', ['action' => 'reject-proposal']),
            'publishUrl' => $view->url('admin/oer-manager', ['action' => 'publish-proposal']),
            'discardUrl' => $view->url('admin/oer-manager', ['action' => 'discard']),
            'unpublishUrl' => $view->url('admin/oer-manager', ['action' => 'unpublish']),
            'reopenUrl' => $view->url('admin/oer-manager', ['action' => 'reopen']),
            'withdrawUrl' => $view->url('admin/oer-manager', ['action' => 'withdraw-proposal']),
        ]);
    }

    /**
     * Old class and workflow values of an item (guardWorkflowValues), ordered
     * by value id like Omeka's `Resource::$values`. One row with null values
     * when the item has none.
     */
    private const WORKFLOW_VALUES_SQL = <<<'SQL'
        SELECT CONCAT(cv.prefix, ':', rc.local_name) AS class, CONCAT(pv.prefix, ':', p.local_name) AS term,
            v.type, v.value, v.uri, v.lang, v.value_resource_id, v.is_public, v.value_annotation_id
        FROM resource r
        LEFT JOIN resource_class rc ON rc.id = r.resource_class_id
        LEFT JOIN vocabulary cv ON cv.id = rc.vocabulary_id
        LEFT JOIN value v ON v.resource_id = r.id AND v.property_id IN (
            SELECT p2.id FROM property p2 JOIN vocabulary v2 ON v2.id = p2.vocabulary_id
            WHERE (v2.prefix = 'curation' AND p2.local_name IN ('status', 'note'))
                OR (v2.prefix = 'schema' AND p2.local_name = 'accessibilitySummary')
                OR (v2.prefix = 'dcterms' AND p2.local_name = 'provenance')
        )
        LEFT JOIN property p ON p.id = v.property_id
        LEFT JOIN vocabulary pv ON pv.id = p.vocabulary_id
        WHERE r.id = ?
        ORDER BY v.id
        SQL;

    /** Values of the annotations of those values, ordered by id. */
    private const WORKFLOW_ANNOTATIONS_SQL = <<<'SQL'
        SELECT v.resource_id, CONCAT(vo.prefix, ':', p.local_name) AS term, v.type, v.value, v.uri, v.lang,
            v.value_resource_id, v.is_public
        FROM value v
        JOIN property p ON p.id = v.property_id
        JOIN vocabulary vo ON vo.id = p.vocabulary_id
        WHERE v.resource_id IN (%s)
        ORDER BY v.id
        SQL;

    /**
     * Rejects a hand-made change of `curation:status`/`curation:note` on a
     * REA (security reviews of TASK-067; rules in `Workflow\StatusGuard`):
     * text, order, type, visibility or annotation alike.
     *
     * A REA is an item that is or was `lrmi:LearningResource`; when it only
     * becomes one now, its old values count as empty, so a status cannot be
     * smuggled in under another class and kept when the class changes back.
     */
    public function guardWorkflowValues(Event $event): void
    {
        $entity = $event->getParam('entity');
        if (!is_object($entity) || !method_exists($entity, 'getValues')) {
            return;
        }
        $services = $this->getServiceLocator();
        $lr = Service\MasterViewQuery::LEARNING_RESOURCE_CLASS_TERM;
        $after = Service\Workflow\StatusGuard::fromEntityValues($entity->getValues());
        $isLearningResource = $lr === Service\Workflow\StatusGuard::term($entity->getResourceClass());

        $stored = [];
        $wasLearningResource = false;
        if (null !== $entity->getId()) {
            $connection = $services->get('Omeka\Connection');
            $rows = $connection->fetchAllAssociative(self::WORKFLOW_VALUES_SQL, [(int) $entity->getId()]);
            $annotationIds = [];
            foreach ($rows as $row) {
                $wasLearningResource = $wasLearningResource || $lr === $row['class'];
                if (!empty($row['value_annotation_id'])) {
                    $annotationIds[] = (int) $row['value_annotation_id'];
                }
            }
            $annotationRows = [] === $annotationIds ? [] : $connection->fetchAllAssociative(
                sprintf(self::WORKFLOW_ANNOTATIONS_SQL, implode(', ', array_fill(0, count($annotationIds), '?'))),
                $annotationIds
            );
            $stored = Service\Workflow\StatusGuard::fromRows($rows, $annotationRows);
        }
        $before = $wasLearningResource ? $stored : [];

        $identity = $services->get('Omeka\AuthenticationService')->getIdentity();
        /** @var Service\Workflow\StatusGuard $guard */
        $guard = $services->get(Service\Workflow\StatusGuard::class);
        $scope = $services->get(Service\Workflow\WorkflowScope::class);
        $entityId = null === $entity->getId() ? null : (int) $entity->getId();
        $isRea = $isLearningResource || $wasLearningResource;
        if ($guard->rejects($before, $after, $isRea, $identity?->getRole(), $scope->covers($entityId))) {
            $message = 'El estado y el motivo del flujo de curación de un recurso educativo solo cambian con '
                . 'sus acciones (proponer, rechazar, publicar…), no a mano.'; // @translate
            $event->getParam('errorStore')->addError(Service\Workflow\WorkflowStatus::STATUS_TERM, $message);
        }

        // ADR-0044: what the workflow recorded is not an editable field, whatever the item's class is now.
        if ($guard->rejectsEvents($stored, $after, $identity?->getRole(), $scope->covers($entityId))) {
            $message = 'El registro de lo que hizo el flujo de curación no se puede añadir, cambiar ni borrar '
                . 'a mano.'; // @translate
            $event->getParam('errorStore')->addError(Service\Workflow\StatusGuard::EVENTS_TERM, $message);
        }

        // ADR-0037: asked last, as it reads the database. An item that becomes a governed REA with this
        // write, new or not, has no warning yet: the one it brings was not written by a curator.
        $warning = Service\Governance\GovernanceFields::ACCESSIBILITY;
        if ([] === ($stored[$warning] ?? []) && [] === ($after[$warning] ?? [])) {
            return;
        }
        $wasGoverned = $wasLearningResource && $this->isGovernedItem($entityId);
        if (null !== $entityId) {
            // Read before the write: nobody may find it afterwards.
            $services->get(Service\Workflow\ReaStateReader::class)->forget($entityId);
        }
        if (
            ($wasGoverned || $this->willBeGoverned($entity, $after))
            && $guard->rejectsAccessibility(
                $wasGoverned ? $stored : [],
                $after,
                $identity?->getRole(),
                $scope->covers($entityId)
            )
        ) {
            $message = 'El aviso de accesibilidad de un recurso educativo solo lo cambian los curadores, '
                . 'desde el panel de la vista maestra.'; // @translate
            $event->getParam('errorStore')->addError($warning, $message);
        }
    }

    /**
     * Whether the hydrated item is a governed REA once saved. ReaWriteGuard has
     * already put a new one on the REA site.
     *
     * @param array<string, list<array>> $after
     */
    private function willBeGoverned(object $entity, array $after): bool
    {
        $siteIds = [];
        foreach (method_exists($entity, 'getSites') ? $entity->getSites() : [] as $site) {
            $siteIds[] = (int) $site->getId();
        }
        return Service\Workflow\GovernedRea::is(
            Service\Workflow\StatusGuard::term($entity->getResourceClass()),
            $siteIds,
            [] !== ($after[Service\Workflow\WorkflowStatus::STATUS_TERM] ?? []),
            $this->getServiceLocator()->get(Service\ReaSite::class)->governingSiteId()
        );
    }

    /**
     * TASK-076: rewrites `lrmi:educationalAlignment` of a REA with the stage
     * subjects of its `schema:about` (DerivedSubjectWriter). Never an error.
     */
    public function deriveSubject(Event $event): void
    {
        $entity = $event->getParam('entity');
        if (
            !is_object($entity)
            || !method_exists($entity, 'getValues')
            || !method_exists($entity, 'getResourceClass')
        ) {
            return;
        }
        $this->getServiceLocator()->get(Service\Curriculum\DerivedSubjectWriter::class)->apply($entity);
    }

    /**
     * TASK-085: rewrites the REA seal (`schema:additionalType`) from the
     * REA's licence, creator and rights holder (ReaSealWriter). Never an error.
     */
    public function deriveSeal(Event $event): void
    {
        $entity = $event->getParam('entity');
        if (
            !is_object($entity)
            || !method_exists($entity, 'getValues')
            || !method_exists($entity, 'getResourceClass')
        ) {
            return;
        }
        $this->getServiceLocator()->get(Service\Seal\ReaSealWriter::class)->apply($entity);
    }

    /**
     * Añade al perfil del usuario los dos campos que gobiernan la vista maestra.
     *
     * Van al fieldset `user-settings`, no a la raíz del formulario: el
     * UserController solo persiste como user settings lo que llega bajo esa
     * clave, así que colgarlos de la raíz los pintaría sin llegar a guardarlos.
     * Los nombres son los que Omeka\Stdlib\Browse compone al leer los settings
     * (`columns_admin_oer_items`, `browse_defaults_admin_oer_items`), y los
     * grupos son los que el propio UserForm ya declara.
     */
    public function addBrowseConfigElements(Event $event): void
    {
        /** @var \Omeka\Form\UserForm $form */
        $form = $event->getTarget();
        $userId = $form->getOption('user_id');
        $settingsFieldset = $form->get('user-settings');

        $settingsFieldset->add([
            'name' => 'columns_admin_oer_items',
            'type' => \Omeka\Form\Element\Columns::class,
            'options' => [
                'element_group' => 'columns',
                'label' => 'Columnas de la vista maestra de recursos educativos', // @translate
                'columns_context' => 'admin',
                'columns_resource_type' => 'oer_items',
                'columns_user_id' => $userId,
            ],
        ]);
        $settingsFieldset->add([
            'name' => 'browse_defaults_admin_oer_items',
            'type' => \Omeka\Form\Element\BrowseDefaults::class,
            'options' => [
                'element_group' => 'browse_defaults',
                'label' => 'Orden por defecto de la vista maestra de recursos educativos', // @translate
                'browse_defaults_context' => 'admin',
                'browse_defaults_resource_type' => 'oer_items',
                'browse_defaults_user_id' => $userId,
            ],
            // browse-defaults-form.js parses this value as JSON on load: core
            // sets it on its own browse defaults elements, so do the same.
            'attributes' => [
                'value' => json_encode($this->getServiceLocator()->get('Omeka\Browse')
                    ->getBrowseConfig('admin', 'oer_items', $userId)),
            ],
        ]);
    }

    /**
     * Comprueba la integridad RDF de un item lrmi:LearningResource tras guardarlo
     * y vuelca las incidencias en el logger de Omeka (RF-006, TASK-005).
     * No bloquea el guardado: la acción sobre errores se decide en un ADR futuro.
     */
    public function handleItemPostSave(Event $event): void
    {
        $item = $event->getParam('response')->getContent();
        if (!$item instanceof ItemRepresentation) {
            return;
        }
        $class = $item->resourceClass();
        if (!$class || $class->term() !== 'lrmi:LearningResource') {
            return;
        }

        $services = $this->getServiceLocator();
        $checker = $services->get(Service\IntegrityChecker::class);
        $result = $checker->check($item);

        if (!$result->isOk()) {
            $logger = $services->get('Omeka\Logger');
            foreach ($result->getIssues() as $issue) {
                $logger->warn(sprintf(
                    'OERManager integrity [%s] item %d – [%s] %s',
                    $issue['severity'],
                    $item->id(),
                    $issue['code'],
                    $issue['message']
                ));
            }
        }
    }
}
