<?php

// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-082, TASK-083, TASK-086: creates the PROVISIONAL themes, reasons and resource types of
 * provisional-vocabularies.json in a development instance, until the content
 * team validates the final ones (T-612 of memoria-rea-ate).
 *
 * The module itself only reads these vocabularies, by id (ADR-0006, ADR-0013,
 * ADR-0018 addendum), so this lives with the harnesses, outside the package.
 *
 * Without --write it only says what it would create. It never deletes
 * anything, edits only as --link-subjects says and never changes the module's settings: it prints the ids to set.
 * Running it again creates only what is missing (themes by dcterms:identifier,
 * reasons by label). The current REA link to the previous axes: do not point
 * the axes setting to the new set before those links are migrated.
 *
 * With --link-subjects it also links each theme to the current subjects
 * (`cur:Materia`) it groups, in `skos:relatedMatch` (ADR-0036): the one case in
 * which it adds values to an existing theme. The names of the JSON file only
 * find the subjects here; what is stored is the link.
 *
 * Usage (inside the container):
 *   php .../OERManager/test/container/provisional-vocabularies.php <admin e-mail> [--link-subjects] [--write]
 */

$email = (string) ($argv[1] ?? '');
$write = in_array('--write', $argv, true);
if ('' === $email || '-' === $email[0]) {
    fwrite(STDERR, "Usage: provisional-vocabularies.php <admin e-mail> [--link-subjects] [--write]\n");
    exit(2);
}
$data = json_decode((string) file_get_contents(__DIR__ . '/provisional-vocabularies.json'), true, 16, JSON_THROW_ON_ERROR);

chdir('/var/www/html');
require 'bootstrap.php';
$services = \Omeka\Mvc\Application::init(require 'application/config/application.config.php')->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$settings = $services->get('Omeka\Settings');
$user = $services->get('Omeka\EntityManager')->getRepository(\Omeka\Entity\User::class)->findOneBy(['email' => $email]);
if (null === $user || 'global_admin' !== $user->getRole()) {
    fwrite(STDERR, "Not a global administrator.\n");
    exit(2);
}
$services->get('Omeka\AuthenticationService')->getStorage()->write($user);

$one = static function (string $resource, string $term) use ($api): int {
    $found = $api->search($resource, ['term' => $term])->getContent();
    return $found ? (int) $found[0]->id() : throw new \RuntimeException("{$term} is not installed.");
};
$property = array_map(static fn (string $term): int => $one('properties', $term), [
    'title' => 'dcterms:title', 'description' => 'dcterms:description',
    'identifier' => 'dcterms:identifier', 'set' => 'schema:inDefinedTermSet',
]);
$siteId = (int) $settings->get('oermanager_curriculum_site_id');

$item = static function (string $class, string $key, string $title, string $text, ?int $setId) use (
    $api,
    $one,
    $property,
    $siteId,
    $write
): ?int {
    $found = $api->search('items', ['per_page' => 2, 'page' => 1, 'property' => [
        ['property' => 'dcterms:identifier', 'type' => 'eq', 'text' => $key],
    ]])->getContent();
    if ($found) {
        printf("  exists  #%d %s\n", $found[0]->id(), $title);
        return (int) $found[0]->id();
    }
    if (!$write) {
        printf("  would create %s\n", $title);
        return null;
    }
    $literal = static fn (string $name, string $value): array => [
        'type' => 'literal', 'property_id' => $property[$name], '@value' => $value,
    ];
    $values = [
        'o:resource_class' => ['o:id' => $one('resource_classes', $class)],
        'o:site' => $siteId > 0 ? [['o:id' => $siteId]] : [],
        'dcterms:title' => [$literal('title', $title)],
        'dcterms:description' => [$literal('description', $text)],
        'dcterms:identifier' => [$literal('identifier', $key)],
    ];
    if (null !== $setId) {
        $values['schema:inDefinedTermSet'] = [[
            'type' => 'resource:item', 'property_id' => $property['set'], 'value_resource_id' => $setId,
        ]];
    }
    $id = (int) $api->create('items', $values)->getContent()->id();
    printf("  created #%d %s\n", $id, $title);
    return $id;
};

$vocab = static function (string $label, array $terms) use ($api, $write): ?int {
    foreach ($api->search('custom_vocabs')->getContent() as $existing) {
        if ($label === $existing->label()) {
            printf("  exists  #%d %s\n", $existing->id(), $label);
            return (int) $existing->id();
        }
    }
    if (!$write) {
        printf("  would create %s (%d terms)\n", $label, count($terms));
        return null;
    }
    $id = (int) $api->create('custom_vocabs', ['o:label' => $label, 'o:lang' => 'es', 'o:terms' => $terms])
        ->getContent()->id();
    printf("  created #%d %s\n", $id, $label);
    return $id;
};

echo $write ? "Writing.\n" : "Dry run: nothing is written.\n";
$setId = $item(
    'schema:DefinedTermSet',
    'tematicas:provisional',
    'Temáticas (provisional)',
    'Temáticas propuestas en T-612, pendientes de validar por el equipo de contenidos.',
    null
);
$themeIds = [];
foreach ($data['themes'] as $theme) {
    $themeIds[$theme['id']] = $item('schema:DefinedTerm', $theme['id'], $theme['title'], $theme['definition'], $setId);
}
if (in_array('--link-subjects', $argv, true)) {
    // «Lengua Extranjera I (Inglés) (Bachillerato)» → itself without the stage, then without the
    // language, then without the year; the first name the file knows wins.
    $names = static function (string $title): array {
        $noStage = trim((string) preg_replace('/\s*\([^()]*\)$/u', '', $title));
        $noLanguage = trim((string) preg_replace('/\s*\([^()]*\)$/u', '', $noStage));
        $year = static fn (string $name): string => (string) preg_replace('/\s+I{1,2}$/u', '', $name);
        return array_map('mb_strtolower', array_unique([$noStage, $noLanguage, $year($noStage), $year($noLanguage)]));
    };
    $byName = [];
    foreach ($data['themes'] as $theme) {
        foreach ($theme['subjects'] as $name) {
            $byName[mb_strtolower($name)][] = $theme['id'];
        }
    }
    $links = [];
    $unknown = [];
    $subjects = $api->search('items', ['resource_class_id' => $one('resource_classes', 'cur:Materia'), 'property' => [
        ['property' => 'skos:changeNote', 'type' => 'nex'],
    ]])->getContent();
    foreach ($subjects as $subject) {
        $found = array_values(array_intersect($names($subject->displayTitle()), array_keys($byName)));
        if (!$found) {
            $unknown[] = $subject->displayTitle();
            continue;
        }
        foreach ($byName[$found[0]] as $themeKey) {
            $links[$themeKey][(int) $subject->id()] = $subject->displayTitle();
        }
    }
    printf("\n%d subjects, %d without theme%s\n", count($subjects), count($unknown), $unknown
        ? ': ' . implode(', ', $unknown) : '');
    $matchId = $one('properties', 'skos:relatedMatch');
    foreach ($data['themes'] as $theme) {
        $wanted = $links[$theme['id']] ?? [];
        $themeId = $themeIds[$theme['id']];
        if (null !== $themeId) {
            $stored = $api->read('items', $themeId)->getContent()->value('skos:relatedMatch', ['all' => true]);
            foreach ($stored as $value) {
                unset($wanted[(int) $value->valueResource()?->id()]);
            }
        }
        printf("  %s %3d links  %s\n", $write ? 'adding' : 'would add', count($wanted), $theme['title']);
        if ($write && $wanted) {
            $api->update('items', $themeId, ['skos:relatedMatch' => array_map(static fn (int $id): array => [
                'type' => 'resource:item', 'property_id' => $matchId, 'value_resource_id' => $id,
            ], array_keys($wanted))], [], ['isPartial' => true, 'collectionAction' => 'append']);
        }
    }
}
$rejectId = $vocab('Motivos de rechazo (provisional)', $data['rejectReasons']);
$discardId = $vocab('Motivos de descarte (provisional)', $data['discardReasons']);
$typeId = $vocab('Tipos de recurso (provisional)', array_column($data['resourceTypes'], 'title'));

echo "\nNo setting was changed. Ids:\n" . json_encode([
    'oermanager_axis_termset_item_id' => $setId,
    'oermanager_reject_reason_vocab_id' => $rejectId,
    'oermanager_discard_reason_vocab_id' => $discardId,
    'oermanager_resource_type_vocab_id' => $typeId,
], JSON_PRETTY_PRINT) . "\n";
echo "\nThe REA template must also point lrmi:learningResourceType to that vocabulary.\n"
    . "Text for «Tipo de recurso sugerido según el fichero»:\n";
foreach ($data['resourceTypes'] as $type) {
    echo implode(', ', $type['extensions']) . ' = ' . $type['title'] . "\n";
}
