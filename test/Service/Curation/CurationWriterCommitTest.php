<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Curation;

use OERManager\Service\Curation\CurationWriter;
use OERManager\Service\Curation\MissingRequiredFieldsException;
use Omeka\Api\Exception\ValidationException;
use Omeka\Api\Manager;
use Omeka\Stdlib\ErrorStore;
use Omeka\Stdlib\Message;
use PHPUnit\Framework\TestCase;

/** TASK-102: a write that Omeka refuses for the template's required fields says which ones. */
final class CurationWriterCommitTest extends TestCase
{
    public function testNamesTheMissingFieldAndKeepsTheErrorStore(): void
    {
        $refusal = $this->refusal(['Licencia']);

        $thrown = $this->commit($refusal);

        self::assertInstanceOf(MissingRequiredFieldsException::class, $thrown);
        self::assertSame(['Licencia'], $thrown->fields());
        self::assertStringStartsWith('Falta un campo obligatorio: Licencia.', $thrown->getMessage());
        // Filling the first of two in the panel is refused naming only the second: it must show the way out.
        self::assertStringContainsString('editor de Omeka', $thrown->getMessage());
        self::assertSame($refusal->getErrorStore(), $thrown->getErrorStore());
        self::assertSame($refusal, $thrown->getPrevious());
    }

    public function testSeveralMissingFieldsPointToTheEditorThatFillsThemTogether(): void
    {
        $thrown = $this->commit($this->refusal(['Licencia', 'Tipo de recurso']));

        self::assertStringContainsString('Licencia, Tipo de recurso', $thrown->getMessage());
        self::assertStringContainsString('editor de Omeka', $thrown->getMessage());
    }

    public function testAnyOtherRefusalGoesOnUntouched(): void
    {
        $other = new ValidationException();
        $store = new ErrorStore();
        $store->addError('o:resource_class', 'Invalid class');
        $other->setErrorStore($store);
        self::assertSame($other, $this->commit($other));

        // Mixed with another cause, naming only the fields would hide it.
        $mixed = $this->refusal(['Licencia']);
        $mixed->getErrorStore()->addError('o:resource_class', 'Invalid class');
        self::assertSame($mixed, $this->commit($mixed));

        $empty = new ValidationException();
        self::assertSame($empty, $this->commit($empty));
    }

    private function commit(ValidationException $refusal): ValidationException
    {
        $api = $this->createMock(Manager::class);
        $api->method('update')->willThrowException($refusal);
        try {
            (new CurationWriter($api))->commit(1, [], []);
        } catch (ValidationException $e) {
            return $e;
        }
        self::fail('The refusal was swallowed.');
    }

    /** @param list<string> $labels */
    private function refusal(array $labels): ValidationException
    {
        $store = new ErrorStore();
        foreach ($labels as $label) {
            $store->addError('o:resource_template_property', new Message(
                'The "%1$s" resource template requires a "%2$s" value',
                'Recurso educativo',
                $label
            ));
        }
        $e = new ValidationException();
        $e->setErrorStore($store);
        return $e;
    }
}
