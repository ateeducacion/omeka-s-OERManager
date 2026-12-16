<?php

namespace OERManager\Service\Ai;

use OERManager\Service\Content\ContentExtractor;
use OERManager\Service\Content\ExtractedContent;
use OERManager\Service\Content\ItemContext;
use OERManager\Service\Content\MediaVisionExtractor;

/**
 * Orquestador de la catalogación IA-assistida (ADR-0007): extrae el contenido
 * textual seguro del item (medios), lo destila en una ficha fiel (ADR-0011) con
 * el modelo de extracción barato, y compone un ItemContext estructurado que pasa
 * a los dos clasificadores (curricular jerárquico + ejes), fusionando sus
 * propuestas en un único mapa que pre-rellena el panel de re-catalogación de 4a.
 * La IA propone; el curador confirma: aquí no se escribe nada en el catálogo.
 */
final class AiCataloguer
{
    public function __construct(
        private ContentExtractor $extractor,
        private MediaVisionExtractor $vision,
        private ContextDistiller $distiller,
        private ClassifierInterface $curricular,
        private ClassifierInterface $tags
    ) {
    }

    /** ADR-0029: the justification of every leaf a package declared. */
    public const DECLARED_JUSTIFICATION = 'Declarado en el paquete eXeLearning'; // @translate

    /** The curricular dimensions a declaration can fill (DeclaredAlignmentResolver). */
    private const DECLARED_DIMENSIONS = ['lrmi:educationalLevel', 'schema:about', 'lrmi:teaches', 'lrmi:assesses'];

    /** A copy with another extractor (the evaluation set's blind mode, spec R3). */
    public function withExtractor(ContentExtractor $extractor): self
    {
        $copy = clone $this;
        $copy->extractor = $extractor;
        return $copy;
    }

    /**
     * @param array<int,array{path:string,mediaType?:string,name?:string,size?:int}> $files
     * @param array<int,array{path:string,mediaType?:string,name?:string,size?:int}> $images
     * @param array<string,mixed>|null $declared ADR-0029: the anchoring an eXeLearning package
     *     declares, resolved in the curriculum by ProposeRunner (`alignment`: ids per dimension,
     *     `unresolved`: what the curriculum lacked). When it resolves any dimension it IS the
     *     curricular proposal and the curricular model is not called; the axes still use it.
     * @param array{courses?:list<int>, subjects?:list<int>} $hint the REA's own course and
     *     course-subject ids, the classifier's starting point (decision 2026-12-16).
     * @return array<string,mixed>
     */
    public function propose(
        string $metadataText,
        array $files,
        array $images = [],
        ?ProgressReporter $progress = null,
        ?array $declared = null,
        array $hint = []
    ): array {
        $declaredAlignment = self::declaredAlignment($declared);
        $progress ??= new NullProgressReporter();
        if ($this->curricular instanceof TraceableInterface) {
            $this->curricular->clearTrace();
        }
        if ($this->tags instanceof TraceableInterface) {
            $this->tags->clearTrace();
        }
        $this->distiller->clearTrace();
        $this->vision->clearTrace();

        // Progreso por fases (TASK-020): total aproximado; las etiquetas son la
        // señal principal, el número es orientativo (algunas fases son condicionales).
        $total = 5;
        $progress->report('Extrayendo contenido', 1, $total);

        // Extrae SOLO el texto de los medios (sin prefijar metadatos): el contexto
        // los mantiene separados con su procedencia (ADR-0011), y el truncado por
        // presupuesto protege el contenido del medio.
        // Latencia por fase (TASK-059): para comparar estrategias por tiempo.
        $timings = array_fill_keys(['extraction_ms', 'vision_ms', 'distillation_ms', 'curricular_ms', 'tags_ms'], 0);
        $clock = microtime(true);
        $lap = static function (string $phase) use (&$timings, &$clock): void {
            $now = microtime(true);
            $timings[$phase] = (int) round(($now - $clock) * 1000);
            $clock = $now;
        };
        $media = $this->extractor->extract('', $files);
        $lap('extraction_ms');

        // Visión (ADR-0011): rescata las imágenes (top-N) y los PDF escaneados que el
        // ContentExtractor no pudo leer. Gobernada por el toggle/proveedor dentro del
        // extractor; off-by-default => no-op sin red. El PDF sin capa de texto se
        // detecta por su motivo de salto.
        $rescuable = $this->rescuablePdfs($files, $media->skipped());
        $this->stopIfRequested($progress);
        if ([] !== $images || [] !== $rescuable) {
            $progress->report('Analizando imágenes y PDF', 2, $total);
        }
        $visionDescriptions = $this->vision->describe($images, $rescuable);
        $lap('vision_ms');
        $context = new ItemContext($metadataText, $media->text(), '', $visionDescriptions);
        if ($hint) {
            // Decision 2026-12-16: the REA's own anchoring as the starting point.
            $context = $context->withHint($hint['courses'] ?? [], $hint['subjects'] ?? []);
        }

        // Destilación (ADR-0011): el modelo barato produce una ficha fiel que usan
        // los pasos gruesos; los pasos finos conservan el crudo de medios.
        $this->stopIfRequested($progress);
        $progress->report('Destilando ficha', 3, $total);
        $ficha = $this->distiller->distill($context);
        $lap('distillation_ms');
        if ('' !== $ficha) {
            $context = $context->withFicha($ficha);
        }

        $alignment = [];
        $justifications = [];
        $suggestions = [];
        if ([] !== $declaredAlignment) {
            // ADR-0029: the package's declaration is the curricular proposal;
            // the curricular model is not called. The axes still are.
            $alignment = $declaredAlignment;
            $justifications = self::declaredJustifications($declaredAlignment);
            if (!$context->isEmpty()) {
                $this->stopIfRequested($progress);
                $progress->report('Ejes temáticos', 5, $total);
                $alignment += $this->tags->classify($context);
                $lap('tags_ms');
            }
        } elseif (!$context->isEmpty()) {
            // Sin señal no hay nada que clasificar: no se gasta ni un token.
            $this->stopIfRequested($progress);
            $progress->report('Clasificación curricular', 4, $total);
            $curricular = $this->curricular->classify($context);
            $lap('curricular_ms');

            $this->stopIfRequested($progress);
            $progress->report('Ejes temáticos', 5, $total);
            $tags = $this->tags->classify($context);
            $lap('tags_ms');

            $alignment = $curricular + $tags;
            // Justificación por saber/criterio (TASK-023): el clasificador
            // curricular la expone si la soporta; los ejes no la llevan.
            $justifications = method_exists($this->curricular, 'getJustifications')
                ? $this->curricular->getJustifications()
                : [];
            // TASK-068 option 2: the next most likely, never one already proposed.
            $suggestions = method_exists($this->curricular, 'getSuggestions')
                ? self::suggestions((array) $this->curricular->getSuggestions(), $alignment)
                : [];
        }

        $result = [
            'alignment' => $alignment,
            'justifications' => $justifications,
            'content' => $this->contentBlock($media, $context->isEmpty()),
            'debug' => [
                'timings' => $timings,
                'content_text' => $context->fineText(),
                'ficha' => $ficha,
                'vision' => $this->vision->getTrace(),
                'distillation' => $this->distiller->getTrace(),
                // A list, always: the debug panel walks it (aiPropose.js).
                'curricular' => [] === $declaredAlignment && $this->curricular instanceof TraceableInterface
                    ? $this->curricular->getTrace() : [],
                'tags' => $this->tags instanceof TraceableInterface
                    ? $this->tags->getTrace() : [],
            ],
        ];
        if ([] !== $suggestions) {
            $result['suggestions'] = $suggestions;
        }
        if ([] !== $declaredAlignment) {
            $result['debug']['curricular_skipped'] = 'declared';
            $result['declared'] = [
                'source' => 'package',
                'unresolved' => array_values(array_map(
                    static fn (array $u): array => [
                        'kind' => (string) ($u['kind'] ?? ''),
                        'value' => (string) ($u['value'] ?? ''),
                    ],
                    array_filter((array) ($declared['unresolved'] ?? []), 'is_array')
                )),
            ];
        }
        return $result;
    }

    /**
     * The resolved dimensions of a declaration, positive ids only; [] when it
     * resolves nothing (ADR-0029 §3: the model path runs).
     *
     * @return array<string,list<int>>
     */
    private static function declaredAlignment(?array $declared): array
    {
        $out = [];
        foreach (self::DECLARED_DIMENSIONS as $dimension) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', (array) ($declared['alignment'][$dimension] ?? [])),
                static fn (int $id): bool => $id > 0
            )));
            if ($ids) {
                $out[$dimension] = $ids;
            }
        }
        return $out;
    }

    /** @return array<string,array<int,string>> */
    /**
     * Knowledge and criteria suggestions without the ones already proposed.
     *
     * @param array<string,mixed> $suggestions
     * @param array<string,list<int>> $alignment
     * @return array<string,list<int>>
     */
    private static function suggestions(array $suggestions, array $alignment): array
    {
        $out = [];
        foreach (['lrmi:teaches', 'lrmi:assesses'] as $dimension) {
            $ids = array_values(array_diff(
                array_map('intval', (array) ($suggestions[$dimension] ?? [])),
                array_map('intval', $alignment[$dimension] ?? [])
            ));
            if ($ids) {
                $out[$dimension] = $ids;
            }
        }
        return $out;
    }

    private static function declaredJustifications(array $alignment): array
    {
        $out = [];
        foreach (['lrmi:teaches', 'lrmi:assesses'] as $dimension) {
            foreach ($alignment[$dimension] ?? [] as $id) {
                $out[$dimension][$id] = self::DECLARED_JUSTIFICATION;
            }
        }
        return $out;
    }

    /**
     * Aborta el propose si el curador pidió cancelar (TASK-020). Se comprueba en
     * los límites de fase; corta al terminar la fase en curso, sin propuesta parcial.
     */
    private function stopIfRequested(ProgressReporter $progress): void
    {
        if ($progress->shouldStop()) {
            throw new JobStoppedException();
        }
    }

    /**
     * PDF cuyo contenido no pudo leerse como texto (escaneado, sin capa de texto,
     * o perdido por una plataforma sin `iconv //TRANSLIT` — TASK-024b):
     * candidatos a rescate por visión. Se identifican por su motivo de salto y se
     * cruzan con los ficheros locales para recuperar la ruta del binario; las
     * entradas internas de un ZIP no tienen ruta y se omiten.
     *
     * `pdf_too_large` entra en la lista SIN confirmación del curador (TASK-026): el
     * tope de parseo es una guarda de memoria del parseo local, y la visión ya no
     * sube el binario —rasteriza las primeras páginas—, así que un PDF de 28 MB
     * cuesta lo mismo que cualquier item con imágenes. La confirmación de TASK-025
     * existía por el coste de subir el original y deja de tener motivo.
     *
     * @param array<int,array{path?:string,mediaType?:string,name?:string,size?:int}> $files
     * @param array<string,string> $skipped nombre => motivo
     * @return array<int,array{path:string,mediaType:string,name:string}>
     */
    private function rescuablePdfs(array $files, array $skipped): array
    {
        $reasons = ['pdf_unreadable', 'pdf_empty', 'pdf_iconv_unsupported', 'pdf_too_large'];
        $rescue = [];
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if ('' === $path) {
                continue;
            }
            $name = (string) ($file['name'] ?? basename($path));
            if (!in_array($skipped[$name] ?? '', $reasons, true)) {
                continue;
            }
            $rescue[] = [
                'path' => $path,
                'mediaType' => (string) ($file['mediaType'] ?? 'application/pdf'),
                'name' => $name,
            ];
        }
        return $rescue;
    }

    /**
     * Bloque `content` común a todos los retornos. `skipped` (nombre => motivo) ya
     * da al panel el detalle de qué medio no aportó y por qué.
     *
     * @return array<string,mixed>
     */
    private function contentBlock(ExtractedContent $media, bool $empty): array
    {
        return [
            'truncated' => $media->isTruncated(),
            'empty' => $empty,
            'sources' => $media->sources(),
            'skipped' => $media->skipped(),
        ];
    }
}
