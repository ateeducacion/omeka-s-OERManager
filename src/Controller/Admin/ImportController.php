<?php

declare(strict_types=1);

namespace OERManager\Controller\Admin;

use Laminas\Log\LoggerInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Validator\Csrf;
use Laminas\View\Model\ViewModel;
use OERManager\Job\ImportLotJob;
use OERManager\Service\Governance\BatchJobLookup;
use OERManager\Service\Import\JobState;
use OERManager\Service\Import\LotFile;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\LotMessages;
use OERManager\Service\Import\PackedJson;
use OERManager\Service\ReaSite;
use Omeka\Api\Manager as ApiManager;
use Omeka\Job\Dispatcher;
use Omeka\Stdlib\Message;

/**
 * «Importar lote» (TASK-118, ADR-0054): `oer:import-lot` for whoever has no console. Uploading a lot only
 * simulates it; the import is launched from the result of that simulation, with the same file and the same
 * options. Both are ImportLotJob, whose arguments hold the lot and the report. Global administrator only
 * (ReaAcl::ADMIN_ONLY): it writes in the name of a curator and decides which servers are asked for files.
 */
class ImportController extends AbstractActionController
{
    public const ROUTE = 'admin/oer-manager-import';
    private const MAX_LOT_BYTES = 5 * 1024 * 1024;
    private const RECENT = 10;
    /**
     * A host name with at least one dot; a leading dot adds its subdomains (LotUrlPolicy). The last part starts
     * with a letter, so an IP address, in any notation, is refused.
     */
    private const HOST = '/^\.?([a-z0-9-]+\.)+[a-z][a-z0-9-]*\z/i';

    public function __construct(
        private readonly BatchJobLookup $jobs,
        private readonly Dispatcher $jobDispatcher,
        private readonly ApiManager $api,
        private readonly ReaSite $reaSite,
        private readonly LoggerInterface $logger
    ) {
    }

    private function csrfValidator(): Csrf
    {
        return new Csrf(['name' => 'oer_import_lot', 'salt' => 'oermanager', 'timeout' => 3600]);
    }

    public function indexAction()
    {
        $last = $this->jobs->latest(ImportLotJob::class, 1)[0]['args'] ?? [];
        return $this->form([
            'curator' => (string) ($last['curator'] ?? ''),
            'hosts' => implode("\n", (array) ($last['hosts'] ?? [])),
            'max_mb' => (string) LotImporter::DEFAULT_MAX_MB,
        ]);
    }

    /** @param array{curator:string, hosts:string, max_mb:string} $form what the fields show */
    private function form(array $form): ViewModel
    {
        $view = new ViewModel([
            'form' => $form,
            'curators' => $this->curators(),
            'siteId' => $this->siteId(),
            'csrf' => $this->csrfValidator()->getHash(),
            'recent' => array_map(
                static fn (array $job): array => ['state' => JobState::of($job)] + $job,
                $this->jobs->latest(ImportLotJob::class, self::RECENT)
            ),
        ]);
        $view->setTemplate('oer-manager/admin/import/index');
        return $view;
    }

    /** Reads the form and launches the simulation. It writes nothing in the catalogue. */
    public function simulateAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute(self::ROUTE);
        }
        $text = fn (string $name): string => is_string($v = $this->params()->fromPost($name)) ? $v : '';
        $form = ['curator' => $text('curator'), 'hosts' => $text('hosts'), 'max_mb' => $text('max_mb')];
        $errors = [];
        if (!$this->csrfValidator()->isValid($text('csrf'))) {
            $errors[] = 'El formulario ha caducado; vuelve a intentarlo.'; // @translate
        }
        $siteId = $this->siteId();
        if (null === $siteId) {
            $errors[] = 'Falta elegir el sitio REA en la configuración.'; // @translate
        }
        if (!isset($this->curators()[$form['curator']])) {
            $errors[] = 'Elige la persona con rol de curador que propone los recursos.'; // @translate
        }
        $hosts = preg_split('/[\s,;]+/', $form['hosts'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ([] === $hosts) {
            $errors[] = 'Escribe al menos un servidor del que se puedan descargar los ficheros.'; // @translate
        }
        foreach ($hosts as $host) {
            if (!preg_match(self::HOST, $host)) {
                // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
                $errors[] = new Message('«%s» no es el nombre de un servidor: escribe solo el nombre, sin https:// ni carpetas.', $host); // @translate
            }
        }
        if (!preg_match('/^[1-9]\d{0,4}\z/', $form['max_mb'])) {
            $errors[] = 'El tamaño máximo debe ser un número entero de MB, de 1 a 99999.'; // @translate
        }
        $lot = $this->uploadedLot($errors);
        if ([] !== $errors) {
            foreach ($errors as $error) {
                $this->messenger()->addError($error);
            }
            return $this->form($form);
        }
        return $this->launch([
            'lot_key' => $lot['lot']['key'],
            'lot' => PackedJson::pack($lot),
            'dry_run' => true,
            'site' => $siteId,
            'curator' => (int) $form['curator'],
            'hosts' => $hosts,
            'max_mb' => (int) $form['max_mb'],
        ]);
    }

    /** Imports the lot of a finished simulation, with its options. */
    public function importAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute(self::ROUTE);
        }
        $id = $this->id($this->params()->fromPost('simulation'));
        $error = $this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))
            ? null : 'El formulario ha caducado; vuelve a intentarlo.'; // @translate
        $job = $this->job($id);
        $report = PackedJson::unpack($job['args']['result'] ?? null);
        if (null === $error && (null === $report || !$job['args']['dry_run'] || isset($report['stopped']))) {
            $error = 'Solo se puede importar un lote con la simulación terminada.'; // @translate
        }
        if (null === $error && $this->importing()) {
            $error = 'Ya hay una importación en curso. Espera a que termine.'; // @translate
        }
        if (null !== $error) {
            $this->messenger()->addError($error);
            return $this->redirect()->toRoute(self::ROUTE);
        }
        $args = array_diff_key($job['args'], ['result' => true, 'counts' => true]);
        return $this->launch(['dry_run' => false, 'simulation' => $id] + $args);
    }

    public function resultAction()
    {
        $id = $this->id($this->params()->fromQuery('id'));
        $job = $this->job($id);
        if (null === $job) {
            return $this->notFound();
        }
        $state = JobState::of($job);
        if (JobState::RUNNING === $state) {
            $this->getResponse()->getHeaders()->addHeaderLine('Refresh', '10');
        }
        $titles = [];
        foreach (PackedJson::unpack($job['args']['lot'] ?? null)['resources'] ?? [] as $resource) {
            if (is_string($resource['key'] ?? null) && is_string($resource['dcterms:title'] ?? null)) {
                $titles[$resource['key']] = $resource['dcterms:title'];
            }
        }
        $view = new ViewModel([
            'id' => $id,
            'job' => $job,
            'state' => $state,
            'report' => PackedJson::unpack($job['args']['result'] ?? null),
            'titles' => $titles,
            'csrf' => $this->csrfValidator()->getHash(),
        ]);
        $view->setTemplate('oer-manager/admin/import/result');
        return $view;
    }

    /** The report as `oer:import-lot` writes it. */
    public function downloadAction()
    {
        $job = $this->job($this->id($this->params()->fromQuery('id')));
        $report = PackedJson::unpack($job['args']['result'] ?? null);
        if (null === $report) {
            return $this->notFound();
        }
        $name = 'resultado-' . preg_replace('/[^a-z0-9-]/', '', (string) $report['lot'])
            . ($report['dry_run'] ? '.dry-run' : '') . '.json';
        $response = $this->getResponse();
        $response->setContent(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR) . "\n");
        $headers = $response->getHeaders();
        $headers->addHeaderLine('Content-Type', 'application/json; charset=utf-8');
        $headers->addHeaderLine('Content-Disposition', 'attachment; filename="' . $name . '"');
        return $response;
    }

    /** @param array<string,mixed> $args */
    private function launch(array $args)
    {
        try {
            $job = $this->jobDispatcher->dispatch(ImportLotJob::class, $args);
        } catch (\Exception $e) {
            $this->logger->err('OERManager import dispatch: ' . $e->getMessage());
            $this->messenger()->addError('No se pudo lanzar el trabajo.'); // @translate
            return $this->redirect()->toRoute(self::ROUTE);
        }
        return $this->redirect()->toRoute(
            self::ROUTE,
            ['action' => 'result'],
            ['query' => ['id' => (int) $job->getId()]]
        );
    }

    /**
     * @param list<string|Message> $errors
     * @return array<string,mixed> the lot as it came in the file; empty with an error
     */
    private function uploadedLot(array &$errors): array
    {
        $file = $this->params()->fromFiles('lot');
        $path = is_array($file) && UPLOAD_ERR_OK === ($file['error'] ?? null) ? (string) $file['tmp_name'] : '';
        if ('' === $path) {
            $errors[] = 'Elige el fichero del lote (lote.json).'; // @translate
            return [];
        }
        if ($file['size'] > self::MAX_LOT_BYTES) {
            $errors[] = 'El fichero del lote pasa de 5 MB: divídelo.'; // @translate
            return [];
        }
        $json = (string) file_get_contents($path);
        // Omeka translates the messages when it shows them.
        $asIs = static fn (string $text): string => $text;
        $fileErrors = LotFile::parse($json)['errors'];
        foreach ($fileErrors as $error) {
            $errors[] = LotMessages::say($error, $asIs);
        }
        return [] === $fileErrors ? json_decode($json, true) : [];
    }

    /** @return array<int,string> user id => «name (email)», curators first */
    private function curators(): array
    {
        $out = [];
        foreach (LotImporter::OWNER_ROLES as $role) {
            $query = ['role' => $role, 'is_active' => 1, 'sort_by' => 'name'];
            foreach ($this->api->search('users', $query)->getContent() as $user) {
                if ($user->isActive()) {
                    $out[(int) $user->id()] = $user->name() . ' (' . $user->email() . ')';
                }
            }
        }
        return $out;
    }

    private function siteId(): ?int
    {
        $siteId = $this->reaSite->siteId();
        return null !== $siteId && $this->reaSite->exists($siteId) ? $siteId : null;
    }

    /** An import that is writing now; the job itself also takes a lock (ImportLotJob). */
    private function importing(): bool
    {
        foreach ($this->jobs->latest(ImportLotJob::class, self::RECENT) as $job) {
            if (!($job['args']['dry_run'] ?? true) && JobState::RUNNING === JobState::of($job)) {
                return true;
            }
        }
        return false;
    }

    private function id(mixed $value): int
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,9}\z/', $value) ? (int) $value : 0;
    }

    /** @return array<string,mixed>|null the job, only if it is one of this screen */
    private function job(int $id): ?array
    {
        $job = 0 === $id ? null : $this->jobs->find($id);
        return ImportLotJob::class === ($job['class'] ?? null) ? $job : null;
    }

    private function notFound()
    {
        $this->messenger()->addError('No hay un resultado de importación con ese número.'); // @translate
        return $this->redirect()->toRoute(self::ROUTE);
    }
}
