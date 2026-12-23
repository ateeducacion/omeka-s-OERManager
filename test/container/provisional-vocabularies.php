<?php

// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-082, TASK-083, TASK-086: creates in a development instance the themes of
 * the content team (2026-12-23) and the PROVISIONAL reasons and resource types
 * of provisional-vocabularies.json, until that team validates them (T-612 of
 * memoria-rea-ate).
 *
 * The module itself only reads these vocabularies, by id (ADR-0006, ADR-0013,
 * ADR-0018 addendum), so this lives with the harnesses, outside the package.
 *
 * Without --write it only says what it would do. It never deletes an item, and
 * never changes the module's settings: it prints the ids to set.
 * Running it again creates what is missing (themes by dcterms:identifier,
 * reasons by label), gives each theme the title and the definition of the file,
 * and takes out of the set the themes the file no longer has, unless a resource
 * still links to them: move those links first with `oer:migrate-axes`, whose
 * mapping reads the titles, so run it before this script renames them.
 * The current REA link to the previous axes: do not point the axes setting to
 * the new set before those links are migrated.
 *
 * The links from each theme to its subjects (ADR-0036) are made by the command
 * `oer:link-axes`, with the same JSON file.
 *
 * Usage (inside the container):
 *   php .../OERManager/test/container/provisional-vocabularies.php <admin e-mail> [--themes-only] [--write]
 */

$email = (string) ($argv[1] ?? '');
$write = in_array('--write', $argv, true);
$themesOnly = in_array('--themes-only', $argv, true);
if ('' === $email || '-' === $email[0]) {
    fwrite(STDERR, "Usage: provisional-vocabularies.php <admin e-mail> [--themes-only] [--write]\n");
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
    $literal = static fn (string $name, string $value): array => [
        'type' => 'literal', 'property_id' => $property[$name], '@value' => $value,
    ];
    if ($found) {
        $id = (int) $found[0]->id();
        $before = (string) $found[0]->value('dcterms:title');
        if ($title === $before && $text === (string) $found[0]->value('dcterms:description')) {
            printf("  exists  #%d %s\n", $id, $title);
            return $id;
        }
        // «append» after clearing the two properties: a partial update that
        // replaces would drop every other value of the item, its links included.
        if ($write) {
            $api->update('items', $id, [
                'clear_property_values' => [$property['title'], $property['description']],
                'dcterms:title' => [$literal('title', $title)],
                'dcterms:description' => [$literal('description', $text)],
            ], [], ['isPartial' => true, 'collectionAction' => 'append']);
        }
        printf("  %s #%d %s\n", $write ? 'updated' : 'would update', $id, $title === $before ? $title : "{$before} -> {$title}");
        return $id;
    }
    if (!$write) {
        printf("  would create %s\n", $title);
        return null;
    }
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
    'Temáticas',
    'Temáticas de los recursos educativos, propuestas por el equipo de contenidos el 23 de diciembre de 2026.',
    null
);
foreach ($data['themes'] as $theme) {
    $item('schema:DefinedTerm', $theme['id'], $theme['title'], $theme['definition'], $setId);
}
if (null !== $setId) {
    $current = array_column($data['themes'], 'id');
    $members = $api->search('items', ['property' => [
        ['property' => 'schema:inDefinedTermSet', 'type' => 'res', 'text' => (string) $setId],
    ]])->getContent();
    foreach ($members as $member) {
        if (in_array((string) $member->value('dcterms:identifier'), $current, true)) {
            continue;
        }
        $links = $api->search('items', ['limit' => 0, 'property' => [
            ['property' => 'dcterms:relation', 'type' => 'res', 'text' => (string) $member->id()],
        ]])->getTotalResults();
        if ($links > 0) {
            printf("  KEPT    #%d %s: %d resources link to it\n", $member->id(), $member->displayTitle(), $links);
            continue;
        }
        if ($write) {
            $api->update('items', $member->id(), [
                'clear_property_values' => [$property['set']],
            ], [], ['isPartial' => true, 'collectionAction' => 'append']);
        }
        printf("  %s #%d %s\n", $write ? 'taken out of the set' : 'would take out of the set', $member->id(), $member->displayTitle());
    }
}
if ($themesOnly) {
    echo "Themes only: the reasons and the resource types were not touched.\n";
    exit(0);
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
echo "\nLinks to the subjects: omeka-s-cli oer:link-axes provisional-vocabularies.json --set <set id> [--write]\n";
echo "\nThe REA template must also point lrmi:learningResourceType to that vocabulary.\n"
    . "Text for «Tipo de recurso sugerido según el fichero»:\n";
foreach ($data['resourceTypes'] as $type) {
    echo implode(', ', $type['extensions']) . ' = ' . $type['title'] . "\n";
}
