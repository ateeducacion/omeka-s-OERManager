<?php

declare(strict_types=1);

namespace OERManager\Service\Axis;

/**
 * TASK-086, ADR-0036: which subjects (`cur:Materia`) each axis groups, from the
 * content team's file. The names only find the subjects; what is stored is the
 * link, so a later change of name breaks nothing.
 */
final class AxisSubjects
{
    /**
     * The first of these that the file has decides, and all the axes that name
     * it get the subject: its identifier, its title without the stage, then
     * without the language, then without the year («Lengua Extranjera II
     * (Inglés) (Bachillerato)» → … → «Lengua Extranjera»).
     *
     * @param array<int,array{title:string,identifiers:list<string>}> $subjects by item id
     * @param array<string,mixed> $data `themes`: {id, subjects}
     * @return array{links:array<string,list<int>>,without:list<string>,unmatched:list<string>}
     *   axis identifier => subject ids; titles of subjects without an axis; entries that name no subject
     */
    public static function plan(array $subjects, array $data): array
    {
        $links = [];
        $axesByName = [];
        $written = [];
        foreach ((array) ($data['themes'] ?? []) as $theme) {
            $axis = (string) ($theme['id'] ?? '');
            $links[$axis] = [];
            foreach (array_filter((array) ($theme['subjects'] ?? []), 'is_string') as $name) {
                $key = mb_strtolower(trim($name));
                $axesByName[$key][$axis] = true;
                $written[$key] = $name;
            }
        }
        $without = [];
        $known = [];
        foreach ($subjects as $id => $subject) {
            $names = self::names($subject['title'], $subject['identifiers']);
            $known += array_fill_keys($names, true);
            $found = array_values(array_filter($names, static fn (string $name): bool => isset($axesByName[$name])));
            if ([] === $found) {
                $without[] = $subject['title'];
                continue;
            }
            foreach (array_keys($axesByName[$found[0]]) as $axis) {
                $links[$axis][] = $id;
            }
        }
        return ['links' => $links, 'without' => $without,
            'unmatched' => array_values(array_diff_key($written, $known))];
    }

    /**
     * @param list<string> $identifiers
     * @return list<string> most specific first
     */
    private static function names(string $title, array $identifiers): array
    {
        $cut = static fn (string $pattern, string $name): string => trim((string) preg_replace($pattern, '', $name));
        $noStage = $cut('/\s*\([^()]*\)$/u', trim($title));
        $noLanguage = $cut('/\s*\([^()]*\)$/u', $noStage);
        $year = '/\s+I{1,2}$/u';
        $names = [...$identifiers, trim($title), $noStage, $noLanguage];
        array_push($names, $cut($year, $noStage), $cut($year, $noLanguage));
        return array_values(array_unique(array_map('mb_strtolower', $names)));
    }
}
