<?php

namespace OERManager\Service;

use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\Llm\LlmSettings;

/**
 * Mapeo entre los settings del módulo y su formulario de configuración
 * (TASK-029).
 *
 * Vivía en `Module::getConfigForm()`/`handleConfigForm()`, donde no había forma
 * de probarlo: ambos métodos exigen el contenedor de servicios de Omeka. Al
 * mover la configuración al menú lateral se extrae aquí, puro y sin una sola
 * referencia al core —el lector entra como `callable`, igual que en
 * `ResourceTypeVocab`—, para que el arnés del host pueda ejercitarlo.
 *
 * Invariante que justifica la clase: la **clave API es write-only**. `read()`
 * no la devuelve nunca y `write()` solo la incluye si llega un valor no vacío,
 * de modo que abrir la configuración y guardar sin tocar el campo no deja el
 * módulo sin credenciales.
 */
class ConfigPayload
{
    /**
     * Settings of the ADR-0009 graph that ADR-0022 removed (TASK-064): the
     * `dcterms:type` literal of each dimension and the framework value. The
     * class of a `cur:` term fixes its dimension; `Module::upgrade()` deletes them.
     */
    public const LEGACY_SETTINGS = [
        'oermanager_type_educationallevel',
        'oermanager_type_about',
        'oermanager_type_teaches',
        'oermanager_type_assesses',
        'oermanager_educational_framework',
    ];

    /** Vocabularios y plantilla de la gobernanza del catálogo (ADR-0013). */
    private const GOVERNANCE_ID_SETTINGS = [
        GovernanceSettings::LICENCE_VOCAB_ID,
        GovernanceSettings::RESOURCE_TYPE_VOCAB_ID,
        GovernanceSettings::PUBLISHER_VOCAB_ID,
        GovernanceSettings::REJECT_REASON_VOCAB_ID,
        GovernanceSettings::DISCARD_REASON_VOCAB_ID,
        GovernanceSettings::REA_TEMPLATE_ID,
    ];

    /**
     * Datos con los que se rellena el formulario.
     *
     * @param callable $get fn(string $key, mixed $default = null): mixed
     * @return array<string,mixed>
     */
    public static function read(callable $get): array
    {
        $data = [
            CurriculumSearch::AXIS_SETTING => $get(CurriculumSearch::AXIS_SETTING),
            CurriculumTerms::SCHEME_SETTING => $get(CurriculumTerms::SCHEME_SETTING),
        ];
        foreach (self::GOVERNANCE_ID_SETTINGS as $setting) {
            $data[$setting] = $get($setting);
        }
        $data[GovernanceSettings::DEFAULT_RIGHTS_HOLDER] = $get(GovernanceSettings::DEFAULT_RIGHTS_HOLDER);
        // TASK-077: the wizard's default licence.
        $data[GovernanceSettings::DEFAULT_LICENCE] = $get(GovernanceSettings::DEFAULT_LICENCE);
        // TASK-082: the extensions that suggest each resource type.
        $data[GovernanceSettings::RESOURCE_TYPE_EXTENSIONS] = (string) $get(
            GovernanceSettings::RESOURCE_TYPE_EXTENSIONS,
            ''
        );
        // TASK-098: the responsible declaration (ADR-0040).
        $data[GovernanceSettings::DECLARATION_TEXT] = (string) $get(GovernanceSettings::DECLARATION_TEXT, '');
        // TASK-110: e-mail notices (ADR-0050).
        $data[GovernanceSettings::MAIL_NOTICES] = (bool) $get(GovernanceSettings::MAIL_NOTICES);
        $data[GovernanceSettings::COUNT_USAGE] = (bool) $get(GovernanceSettings::COUNT_USAGE);
        $data[GovernanceSettings::PUBLICATION_RECORD] = (bool) $get(GovernanceSettings::PUBLICATION_RECORD);
        $data[GovernanceSettings::MAIL_TEAM] = (string) $get(GovernanceSettings::MAIL_TEAM, '');
        // TASK-067: the REA site (ADR-0023 §1.4).
        $data[ReaSite::SETTING] = $get(ReaSite::SETTING);
        // TASK-069: the «Currículo» site (ADR-0023 §1.5).
        $data[CurriculumSite::SETTING] = $get(CurriculumSite::SETTING);

        // Conexión LLM (TASK-010, ADR-0008). La clave API NO se devuelve en
        // claro: el campo se pinta vacío y solo se actualiza si el admin escribe.
        $data[LlmSettings::ENABLED] = (bool) $get(LlmSettings::ENABLED);
        $data[LlmSettings::PROVIDER] = $get(LlmSettings::PROVIDER, LlmSettings::PROVIDER_ANTHROPIC);
        $data[LlmSettings::BASE_URL] = $get(LlmSettings::BASE_URL);
        $data[LlmSettings::MODEL] = $get(LlmSettings::MODEL);
        $data[LlmSettings::CONTENT_TOKEN_CAP] = $get(
            LlmSettings::CONTENT_TOKEN_CAP,
            LlmSettings::DEFAULT_CONTENT_TOKEN_CAP
        );
        // Perfil de inferencia compartido (paridad entre proveedores).
        $data[LlmSettings::TEMPERATURE] = $get(LlmSettings::TEMPERATURE);
        $data[LlmSettings::MAX_TOKENS] = $get(LlmSettings::MAX_TOKENS, LlmSettings::DEFAULT_MAX_TOKENS);
        // Capa de contexto del LLM (ADR-0011): extracción/visión.
        $data[LlmSettings::EXTRACTION_MODEL] = $get(LlmSettings::EXTRACTION_MODEL);
        $data[LlmSettings::VISION_ENABLED] = (bool) $get(LlmSettings::VISION_ENABLED);
        $data[LlmSettings::VISION_MAX_IMAGES] = $get(
            LlmSettings::VISION_MAX_IMAGES,
            LlmSettings::DEFAULT_VISION_MAX_IMAGES
        );
        $data[LlmSettings::VISION_MAX_PDF_BYTES] = $get(
            LlmSettings::VISION_MAX_PDF_BYTES,
            LlmSettings::DEFAULT_VISION_MAX_PDF_BYTES
        );
        // Modelo de decisiones para saberes y criterios (TASK-062, ADR-0021).
        $data[LlmSettings::DECISION_ENABLED] = (bool) $get(LlmSettings::DECISION_ENABLED);
        $data[LlmSettings::DECISION_MODEL] = (string) ($get(LlmSettings::DECISION_MODEL)
            ?: LlmSettings::DEFAULT_DECISION_MODEL);
        $data[LlmSettings::DECISION_THRESHOLD] = LlmSettings::parseDecisionThreshold(
            $get(LlmSettings::DECISION_THRESHOLD)
        );
        $caps = LlmSettings::decisionCaps(
            $get(LlmSettings::DECISION_MAX_TEACHES),
            $get(LlmSettings::DECISION_MAX_ASSESSES)
        );
        $data[LlmSettings::DECISION_MAX_TEACHES] = $caps['lrmi:teaches'];
        $data[LlmSettings::DECISION_MAX_ASSESSES] = $caps['lrmi:assesses'];
        // TASK-068: reasoning effort and the reranker of Jev's candidates, off by default.
        $data[LlmSettings::REASONING_EFFORT] = LlmSettings::parseReasoningEffort($get(LlmSettings::REASONING_EFFORT));
        $data[LlmSettings::RERANK_MODEL] = (string) $get(LlmSettings::RERANK_MODEL, '');
        $data[LlmSettings::RERANK_REASONING_EFFORT] = LlmSettings::parseReasoningEffort(
            $get(LlmSettings::RERANK_REASONING_EFFORT)
        );
        return $data;
    }

    /**
     * Settings a persistir a partir del POST. La clave API solo aparece en el
     * resultado si el admin introdujo una: lo que no está en el array no se
     * escribe, y así un campo en blanco no borra la credencial guardada.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function write(array $post): array
    {
        $axisId = (int) ($post[CurriculumSearch::AXIS_SETTING] ?? 0);
        $settings = [
            CurriculumSearch::AXIS_SETTING => $axisId > 0 ? $axisId : null,
            // Curriculum item set (TASK-064, ADR-0022): null = detect it. The
            // controller checks that the id is a curriculum before saving it.
            CurriculumTerms::SCHEME_SETTING => GovernanceSettings::parseId(
                $post[CurriculumTerms::SCHEME_SETTING] ?? null
            ),
        ];

        // Gobernanza del catálogo (ADR-0013). Los artefactos se identifican por
        // id; un valor vacío o no numérico se guarda como null = «sin
        // configurar», que hace degradar el campo a texto libre en vez de romper.
        foreach (self::GOVERNANCE_ID_SETTINGS as $setting) {
            $settings[$setting] = GovernanceSettings::parseId($post[$setting] ?? null);
        }
        $settings[GovernanceSettings::DEFAULT_RIGHTS_HOLDER] = GovernanceSettings::parseRightsHolder(
            $post[GovernanceSettings::DEFAULT_RIGHTS_HOLDER] ?? null
        );
        $settings[GovernanceSettings::DEFAULT_LICENCE] = GovernanceSettings::parseDefaultLicence(
            $post[GovernanceSettings::DEFAULT_LICENCE] ?? null
        );
        $settings[GovernanceSettings::RESOURCE_TYPE_EXTENSIONS] = GovernanceSettings::parseTypeExtensions(
            $post[GovernanceSettings::RESOURCE_TYPE_EXTENSIONS] ?? null
        );
        $settings[GovernanceSettings::DECLARATION_TEXT] = GovernanceSettings::parseDeclaration(
            $post[GovernanceSettings::DECLARATION_TEXT] ?? null
        );
        // TASK-110: only valid addresses are kept.
        $settings[GovernanceSettings::MAIL_NOTICES] = !empty($post[GovernanceSettings::MAIL_NOTICES]);
        $settings[GovernanceSettings::COUNT_USAGE] = !empty($post[GovernanceSettings::COUNT_USAGE]);
        $settings[GovernanceSettings::PUBLICATION_RECORD] = !empty($post[GovernanceSettings::PUBLICATION_RECORD]);
        $settings[GovernanceSettings::MAIL_TEAM] = implode("\n", GovernanceSettings::parseAddresses(
            $post[GovernanceSettings::MAIL_TEAM] ?? null
        ));
        // TASK-067: null = not configured, «REA sin sitio REA» not evaluated.
        // The controller checks that the site exists before saving it.
        $settings[ReaSite::SETTING] = GovernanceSettings::parseId($post[ReaSite::SETTING] ?? null);
        // TASK-069: null = not configured; the controller checks the site exists.
        $settings[CurriculumSite::SETTING] = GovernanceSettings::parseId($post[CurriculumSite::SETTING] ?? null);

        // Conexión LLM (TASK-010, ADR-0008).
        $settings[LlmSettings::ENABLED] = !empty($post[LlmSettings::ENABLED]);
        $provider = (string) ($post[LlmSettings::PROVIDER] ?? LlmSettings::PROVIDER_ANTHROPIC);
        $allowed = [LlmSettings::PROVIDER_ANTHROPIC, LlmSettings::PROVIDER_OPENAI];
        $settings[LlmSettings::PROVIDER] = in_array($provider, $allowed, true)
            ? $provider
            : LlmSettings::PROVIDER_ANTHROPIC;
        $settings[LlmSettings::BASE_URL] = trim((string) ($post[LlmSettings::BASE_URL] ?? ''));
        $settings[LlmSettings::MODEL] = trim((string) ($post[LlmSettings::MODEL] ?? ''));
        $cap = (int) ($post[LlmSettings::CONTENT_TOKEN_CAP] ?? 0);
        $settings[LlmSettings::CONTENT_TOKEN_CAP] = $cap > 0 ? $cap : LlmSettings::DEFAULT_CONTENT_TOKEN_CAP;

        // Perfil de inferencia compartido: temperatura vacía/no válida = no enviar.
        $temperature = LlmSettings::parseTemperature($post[LlmSettings::TEMPERATURE] ?? null);
        $settings[LlmSettings::TEMPERATURE] = null === $temperature ? '' : (string) $temperature;
        $settings[LlmSettings::MAX_TOKENS] = LlmSettings::parseMaxTokens($post[LlmSettings::MAX_TOKENS] ?? null);

        // Capa de contexto del LLM (ADR-0011): modelo de extracción + visión. La
        // visión arranca apagada (egress de binarios a un tercero); el modelo de
        // extracción vacío cae al del clasificador (lo resuelve la factoría).
        $settings[LlmSettings::EXTRACTION_MODEL] = trim((string) ($post[LlmSettings::EXTRACTION_MODEL] ?? ''));
        $settings[LlmSettings::VISION_ENABLED] = !empty($post[LlmSettings::VISION_ENABLED]);
        $maxImages = (int) ($post[LlmSettings::VISION_MAX_IMAGES] ?? 0);
        $settings[LlmSettings::VISION_MAX_IMAGES] = $maxImages > 0
            ? $maxImages
            : LlmSettings::DEFAULT_VISION_MAX_IMAGES;
        // Tope de envío de PDF a visión, separado del de parseo (TASK-025).
        $settings[LlmSettings::VISION_MAX_PDF_BYTES] = LlmSettings::parseVisionMaxPdfBytes(
            $post[LlmSettings::VISION_MAX_PDF_BYTES] ?? null
        );

        // Modelo de decisiones (TASK-062, ADR-0021): apagado si no se marca; modelo
        // vacío = el de por defecto (lo resuelve la factoría); umbral y topes no
        // válidos caen a la configuración adoptada.
        $settings[LlmSettings::DECISION_ENABLED] = !empty($post[LlmSettings::DECISION_ENABLED]);
        $settings[LlmSettings::DECISION_MODEL] = trim((string) ($post[LlmSettings::DECISION_MODEL] ?? ''));
        $settings[LlmSettings::DECISION_THRESHOLD] = LlmSettings::parseDecisionThreshold(
            $post[LlmSettings::DECISION_THRESHOLD] ?? null
        );
        $caps = LlmSettings::decisionCaps(
            $post[LlmSettings::DECISION_MAX_TEACHES] ?? null,
            $post[LlmSettings::DECISION_MAX_ASSESSES] ?? null
        );
        $settings[LlmSettings::DECISION_MAX_TEACHES] = $caps['lrmi:teaches'];
        $settings[LlmSettings::DECISION_MAX_ASSESSES] = $caps['lrmi:assesses'];

        // TASK-068: an unknown effort is off; an empty reranker model means no reranker.
        $settings[LlmSettings::REASONING_EFFORT] = LlmSettings::parseReasoningEffort(
            $post[LlmSettings::REASONING_EFFORT] ?? null
        );
        $rerankModel = $post[LlmSettings::RERANK_MODEL] ?? '';
        $settings[LlmSettings::RERANK_MODEL] = is_string($rerankModel) ? trim($rerankModel) : '';
        $settings[LlmSettings::RERANK_REASONING_EFFORT] = LlmSettings::parseReasoningEffort(
            $post[LlmSettings::RERANK_REASONING_EFFORT] ?? null
        );

        // Clave API write-only: solo se sobrescribe si llega un valor no vacío.
        $apiKey = (string) ($post[LlmSettings::API_KEY] ?? '');
        if ('' !== trim($apiKey)) {
            $settings[LlmSettings::API_KEY] = $apiKey;
        }
        return $settings;
    }

    /**
     * The ids the form cannot check alone, as the configuration page saves
     * them (TASK-064, TASK-067, TASK-069): the curriculum item set must be
     * identified as `<base>id/curriculo` (an empty one stores the single
     * curriculum item set found, if any) and the REA and «Currículo» sites
     * must exist. A rejected id is left out of the settings, so the stored
     * value stays. Only keys present in $settings are checked.
     *
     * @param array<string,mixed> $settings from write()
     * @return array{0: array<string,mixed>, 1: array<string,int>} the settings to
     *     store and the rejected ids, by setting
     */
    public static function checkTargets(array $settings, CurriculumTerms $terms, ReaSite $reaSite): array
    {
        $rejected = [];
        if (array_key_exists(CurriculumTerms::SCHEME_SETTING, $settings)) {
            $id = $settings[CurriculumTerms::SCHEME_SETTING];
            if (null === $id) {
                $settings[CurriculumTerms::SCHEME_SETTING] = $terms->detectSchemeId();
            } elseif (!$terms->isScheme($id)) {
                $rejected[CurriculumTerms::SCHEME_SETTING] = $id;
            }
        }
        foreach ([ReaSite::SETTING, CurriculumSite::SETTING] as $site) {
            $id = $settings[$site] ?? null;
            if (null !== $id && !$reaSite->exists($id)) {
                $rejected[$site] = $id;
            }
        }
        return [array_diff_key($settings, $rejected), $rejected];
    }
}
