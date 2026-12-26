<?php

declare(strict_types=1);

namespace OERManager\Service;

use OERManager\Service\Workflow\DeclarationHtml;

/**
 * Claves de configuración de la gobernanza del catálogo (ADR-0013).
 *
 * Regla «sembrar, no poseer»: el módulo consume lo que ya existe (el CustomVocab
 * de tipos de recurso) y siembra bajo demanda lo que no existe (el de licencias y
 * la plantilla REA), pero en los dos casos identifica el artefacto por **id en un
 * setting, nunca por etiqueta** — las etiquetas cambian con el idioma y con la
 * edición del admin.
 *
 * `parseId()` devuelve `null` para «no configurado», que es la condición con la
 * que el campo degrada a texto libre en vez de romper (mismo patrón que
 * CurriculumSearch, que devuelve [] cuando su setting está vacío).
 */
final class GovernanceSettings
{
    /**
     * CustomVocab de licencias (dcterms:license, de tipo URI — ADR-0019). La
     * siembra bajo demanda de ADR-0013 no está implementada; si se implementa,
     * debe crear un vocabulario de tipo URI.
     */
    public const LICENCE_VOCAB_ID = 'oermanager_licence_vocab_id';

    /**
     * CustomVocab de tipos de recurso (lrmi:learningResourceType). El módulo NO lo
     * crea: en la instalación de referencia ya existe («Tipos de recursos», 29
     * términos en 7 familias) y duplicarlo competiría con el que alguien diseñó.
     */
    public const RESOURCE_TYPE_VOCAB_ID = 'oermanager_resource_type_vocab_id';

    /**
     * File extensions that suggest each resource type in the wizard (TASK-082,
     * ADR-0038), as text: see ResourceTypeExtensions. Empty: no suggestion.
     */
    public const RESOURCE_TYPE_EXTENSIONS = 'oermanager_resource_type_extensions';

    /**
     * Plantilla REA (resource_template). Saber CUÁL es permite a IntegrityChecker
     * distinguir «la» plantilla de «otra cualquiera»: sin este setting, asignar una
     * plantilla cualquiera cambia las reglas de validación y silencia los avisos.
     */
    public const REA_TEMPLATE_ID = 'oermanager_rea_template_id';

    /** CustomVocab of publishers (RF-015). Seeded by nobody: the admin creates it. */
    public const PUBLISHER_VOCAB_ID = 'oermanager_publisher_vocab_id';

    /**
     * CustomVocab of the reasons to reject a proposal (TASK-039). Created by
     * hand, never by the module; empty means the reason is free text.
     */
    public const REJECT_REASON_VOCAB_ID = 'oermanager_reject_reason_vocab_id';

    /** CustomVocab of the reasons to discard a REA (TASK-039, ADR-0023). Created by hand. */
    public const DISCARD_REASON_VOCAB_ID = 'oermanager_discard_reason_vocab_id';

    /** Titular de derechos por defecto al rellenar la ficha (RF-015). */
    public const DEFAULT_RIGHTS_HOLDER = 'oermanager_default_rights_holder';

    /**
     * Licence the wizard proposes when the file declares none (TASK-077):
     * a URI of the licence vocabulary, or empty for no default.
     */
    public const DEFAULT_LICENCE = 'oermanager_default_licence';

    /**
     * Text of the responsible declaration that «Proponer» asks to accept
     * (ADR-0040). Empty: nothing is asked.
     */
    public const DECLARATION_TEXT = 'oermanager_declaration_text';

    /** E-mail notices of the workflow, off by default, and who hears of a proposal (TASK-110, ADR-0050). */
    public const MAIL_NOTICES = 'oermanager_mail_notices';
    public const MAIL_TEAM = 'oermanager_mail_team';
    private const MAX_ADDRESSES = 20;

    /** Count openings and downloads, off by default (TASK-112, ADR-0051). */
    public const COUNT_USAGE = 'oermanager_count_usage';

    /** Offer the record of publication to each owner, off by default (TASK-113, ADR-0052). */
    public const PUBLICATION_RECORD = 'oermanager_publication_record';

    public const MAX_DECLARATION_LEN = 20000;

    /** Tope del titular por defecto: es una etiqueta, no un texto libre. */
    public const MAX_RIGHTS_HOLDER_LEN = 200;

    /**
     * Id del artefacto configurado, o null si no lo está. Solo enteros positivos:
     * un 0, un valor vacío o un texto se tratan como «sin configurar».
     */
    public static function parseId(mixed $raw): ?int
    {
        if (is_array($raw) || null === $raw) {
            return null;
        }
        $value = trim((string) $raw);
        if ('' === $value || !is_numeric($value)) {
            return null;
        }
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    /** Titular de derechos saneado: recortado y acotado en longitud. */
    public static function parseRightsHolder(mixed $raw): string
    {
        if (is_array($raw) || null === $raw) {
            return '';
        }
        return mb_substr(trim((string) $raw), 0, self::MAX_RIGHTS_HOLDER_LEN);
    }

    /**
     * The declaration to store: plain text as written, with the line breaks of any browser made equal, or HTML
     * with only the allowed tags (ADR-0043). Its version depends on both.
     */
    public static function parseDeclaration(mixed $raw): string
    {
        return is_string($raw)
            ? DeclarationHtml::clean(
                mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $raw)), 0, self::MAX_DECLARATION_LEN)
            )
            : '';
    }

    /** The extensions text as written, so that a line with a mistake can be corrected. */
    public static function parseTypeExtensions(mixed $raw): string
    {
        return is_string($raw) ? mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $raw)), 0, 5000) : '';
    }

    /** Default licence: an http(s) URI of at most 500 characters, or '' (none). */
    public static function parseDefaultLicence(mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $uri = trim($raw);
        $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));
        $isWeb = false !== filter_var($uri, FILTER_VALIDATE_URL) && in_array($scheme, ['http', 'https'], true);
        return $isWeb && mb_strlen($uri) <= 500 ? $uri : '';
    }

    /**
     * The valid addresses of a text with one per line or separated by commas.
     *
     * @return list<string>
     */
    public static function parseAddresses(mixed $raw): array
    {
        $parts = preg_split('/[\s,;]+/', is_scalar($raw) ? (string) $raw : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $valid = array_filter($parts, static fn (string $a): bool => false !== filter_var($a, FILTER_VALIDATE_EMAIL));
        return array_slice(array_values(array_unique($valid)), 0, self::MAX_ADDRESSES);
    }
}
