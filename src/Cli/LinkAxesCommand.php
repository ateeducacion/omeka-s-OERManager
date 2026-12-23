<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Service\Axis\AxisSubjects;
use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

/**
 * TASK-086, ADR-0036: links each thematic axis to the subjects it groups (`skos:relatedMatch`), which is what
 * the wizard and the re-cataloguer read to suggest an axis. It only adds links, so it can run again after a
 * curriculum release; it never removes one and never writes on the curriculum. Simulates without --write.
 */
final class LinkAxesCommand extends AbstractOerCommand
{
    private const PER_PAGE = 100;

    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:link-axes')
            ->description('Link the thematic axes to the subjects they group; simulates without --write')
            ->argument('<source>', 'JSON file: {"themes": [{"id": axis identifier, "subjects": [name or identifier]}]}')
            ->option('--set <id>', 'Item ID of the schema:DefinedTermSet (default: the one in the configuration)')
            ->option('--write', 'Write the links; without it nothing is written')
            ->usage('oer:link-axes axes.json --set 63895')
            ->usage('oer:link-axes axes.json --write')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $source = (string) $input->value('source');
        $data = json_decode((string) @file_get_contents($source), true);
        if (!is_array($data) || !is_array($data['themes'] ?? null) || [] === $data['themes']) {
            throw new \InvalidArgumentException("'{$source}' is not a readable JSON file with themes.");
        }
        $write = (bool) $input->value('write');
        $api = $context->omeka()->getApi();
        $settings = $this->services($context)->get('Omeka\Settings');
        $set = $input->value('set') ?? $settings->get(CurriculumSearch::AXIS_SETTING);
        $setId = self::parseId((string) $set, 'Axes set');

        $axes = [];
        $found = $api->search('items', ['property' => [
            ['property' => CurriculumSearch::IN_TERMSET_TERM, 'type' => 'res', 'text' => (string) $setId],
        ]])->getContent();
        foreach ($found as $axis) {
            $axes[(string) $axis->value(CurModel::IDENTIFIER)] = $axis;
        }
        $subjects = $this->subjects($context, (int) $settings->get(CurriculumTerms::SCHEME_SETTING));
        $plan = AxisSubjects::plan($subjects, $data);
        $missing = array_diff(array_map('strval', array_keys($plan['links'])), array_map('strval', array_keys($axes)));
        if ([] !== $missing) {
            throw new \InvalidArgumentException("Nothing done, these axes are not in the set {$setId}: "
                . implode(', ', $missing) . '.');
        }

        $propertyId = $this->termId($context, 'properties', CurriculumSearch::AXIS_SUBJECT_TERM);
        $table = [];
        $total = 0;
        foreach ($plan['links'] as $identifier => $wanted) {
            $axis = $axes[$identifier];
            $stored = array_column(CurModel::refs($axis, CurriculumSearch::AXIS_SUBJECT_TERM), 'id');
            $new = array_values(array_diff($wanted, $stored));
            if ($write && [] !== $new) {
                $api->update('items', $axis->id(), [CurriculumSearch::AXIS_SUBJECT_TERM => array_map(
                    static fn (int $id): array => ['type' => 'resource:item', 'property_id' => $propertyId,
                        'value_resource_id' => $id],
                    $new
                )], [], ['isPartial' => true, 'collectionAction' => 'append']);
            }
            $total += count($new);
            $table[] = ['axis' => $axis->id(), 'title' => $axis->displayTitle(), 'linked' => count($stored),
                'added' => count($new),
                'subjects' => implode(', ', array_map(static fn (int $id): string => $subjects[$id]['title'], $new))];
        }
        $context->output()->formatted($table, OutputFormat::Table);
        if ([] !== $plan['unmatched']) {
            $context->reporter()->warning('Entries of the file that name no current subject: '
                . implode(', ', $plan['unmatched']) . '.');
        }
        if ([] !== $plan['without']) {
            $context->reporter()->warning('Subjects without an axis: ' . implode(', ', $plan['without']) . '.');
        }
        $context->reporter()->success(($write ? '' : 'Simulation, nothing written: ') . "{$total} links added, "
            . count($subjects) . ' current subjects.');
        return 0;
    }

    /** @return array<int,array{title:string,identifiers:list<string>}> the current subjects of the curriculum */
    private function subjects(Context $context, int $curriculumSetId): array
    {
        if ($curriculumSetId <= 0) {
            throw new \InvalidArgumentException('The module configuration has no curriculum item set.');
        }
        $api = $context->omeka()->getApi();
        $classId = $this->termId($context, 'resource_classes', CurModel::MATERIA);
        $subjects = [];
        $page = 1;
        do {
            $items = $api->search('items', CurModel::termsQuery(
                $curriculumSetId,
                $classId,
                '',
                self::PER_PAGE,
                $page++
            ))->getContent();
            foreach ($items as $item) {
                $subjects[(int) $item->id()] = ['title' => CurModel::label($item), 'identifiers' => array_map(
                    static fn ($value): string => trim((string) $value),
                    $item->value(CurModel::IDENTIFIER, ['all' => true, 'default' => []])
                )];
            }
        } while (count($items) === self::PER_PAGE);
        if ([] === $subjects) {
            throw new \InvalidArgumentException("The item set {$curriculumSetId} has no current subjects.");
        }
        return $subjects;
    }

    private function termId(Context $context, string $resource, string $term): int
    {
        $found = $context->omeka()->getApi()->search($resource, ['term' => $term])->getContent();
        return $found ? (int) $found[0]->id() : throw new \InvalidArgumentException("{$term} is not installed.");
    }
}
