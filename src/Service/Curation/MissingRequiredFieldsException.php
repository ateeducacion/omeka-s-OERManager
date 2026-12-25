<?php

declare(strict_types=1);

namespace OERManager\Service\Curation;

use Omeka\Api\Exception\ValidationException;
use Omeka\Stdlib\Message;

/**
 * Omeka refused the write because the item's template requires fields that
 * the item would not have (TASK-102). The core's own exception carries no
 * message, only its error store, so every caller answered «Error inesperado».
 *
 * Its message is safe to show and names the fields. It stays a
 * ValidationException with the same error store: the wizard and the importer
 * read their reasons from there.
 */
class MissingRequiredFieldsException extends ValidationException
{
    public const CODE = 'missing_required';

    /** Key and message of the core, `AbstractResourceEntityAdapter::validateEntity()`. */
    private const STORE_KEY = 'o:resource_template_property';

    /** @var list<string> */
    private array $fields = [];

    /** Null when the refusal has any other cause: the original goes on as it is. */
    public static function from(ValidationException $e): ?self
    {
        $errors = (array) $e->getErrorStore()->getErrors();
        if ([self::STORE_KEY] !== array_keys($errors)) {
            return null;
        }
        $fields = [];
        foreach ((array) $errors[self::STORE_KEY] as $message) {
            // The arguments are the template's label and the field's.
            $label = $message instanceof Message ? trim((string) ($message->getArgs()[1] ?? '')) : '';
            if ('' === $label) {
                return null;
            }
            $fields[] = $label;
        }
        $fields = array_values(array_unique($fields));
        if ([] === $fields) {
            return null;
        }
        $missing = new self(self::text($fields), 0, $e);
        $missing->setErrorStore($e->getErrorStore());
        $missing->fields = $fields;
        return $missing;
    }

    /** @return list<string> labels of the template, as its form shows them */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * The panel saves one field at a time, so with two or more missing only
     * Omeka's editor can fill them together. The text for one says it too:
     * filling the first of two in the panel is refused naming only the second.
     *
     * @param list<string> $fields
     */
    private static function text(array $fields): string
    {
        $text = 1 === count($fields)
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            ? 'Falta un campo obligatorio: %s. Complétalo y vuelve a intentarlo; si te faltan varios, rellénalos a la vez en el editor de Omeka.' // @translate
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            : 'Faltan campos obligatorios: %s. Complétalos a la vez en el editor de Omeka y vuelve a intentarlo.'; // @translate
        return sprintf($text, implode(', ', $fields));
    }
}
