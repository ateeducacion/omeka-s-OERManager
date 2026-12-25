<?php

/**
 * Prepares the instance of `disposable-omeka.sh`: what blueprint.json could
 * not load without network, and the least the module needs to work.
 *
 * It creates, only when missing: the terms of `lrmi`, `schema`, `curation` and
 * `skos` that the module names, the REA site and a second site, a REA template
 * and one draft REA. The vocabularies are a TEST SUBSET, not the published ones.
 * There is no curriculum: the harnesses that need one are out of its reach.
 */

if (PHP_SAPI !== 'cli' || '1' !== getenv('OER_VERIFY_DISPOSABLE')) {
    fwrite(STDERR, "Only inside the container of disposable-omeka.sh\n");
    exit(2);
}

chdir('/var/www/html');
require 'bootstrap.php';

$services = \Omeka\Mvc\Application::init(require 'application/config/application.config.php')->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$em = $services->get('Omeka\EntityManager');
$settings = $services->get('Omeka\Settings');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin'], ['id' => 'ASC']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

$vocabularies = [
    'lrmi' => ['http://purl.org/dcx/lrmi-terms/', ['LearningResource'], [
        'educationalLevel', 'teaches', 'assesses', 'learningResourceType', 'educationalAlignment',
        'educationalFramework',
    ]],
    'schema' => ['https://schema.org/', ['DefinedTermSet', 'DefinedTerm'], [
        'about', 'isPartOf', 'additionalType', 'url', 'targetPopulation', 'position', 'inDefinedTermSet',
        'accessibilitySummary',
    ]],
    'curation' => ['https://omeka.org/s/vocabs/curation/', [], ['status', 'note', 'data']],
    'skos' => ['http://www.w3.org/2004/02/skos/core#', ['Concept'], [
        'prefLabel', 'notation', 'definition', 'broader', 'changeNote', 'relatedMatch', 'scopeNote',
    ]],
];
$members = static fn (array $names): array => array_map(
    static fn (string $name): array => ['o:local_name' => $name, 'o:label' => $name],
    $names
);
foreach ($vocabularies as $prefix => [$uri, $classes, $properties]) {
    if ($api->search('vocabularies', ['prefix' => $prefix])->getContent()) {
        echo "vocabulary $prefix: already there\n";
        continue;
    }
    $api->create('vocabularies', [
        'o:prefix' => $prefix,
        'o:namespace_uri' => $uri,
        'o:label' => "$prefix (test subset)",
        'o:class' => $members($classes),
        'o:property' => $members($properties),
    ]);
    echo "vocabulary $prefix: test subset created\n";
}

$siteIds = [];
foreach (['oer-manager' => 'REA (verify)', 'verify-other' => 'Other (verify)'] as $slug => $title) {
    $found = $api->search('sites', ['slug' => $slug])->getContent();
    $site = $found ? $found[0] : $api->create('sites', [
        'o:title' => $title,
        'o:slug' => $slug,
        'o:theme' => 'default',
        'o:is_public' => true,
    ])->getContent();
    $siteIds[] = (int) $site->id();
}
$settings->set(\OERManager\Service\ReaSite::SETTING, $siteIds[0]);

$classId = (int) $api->search('resource_classes', ['term' => 'lrmi:LearningResource'])->getContent()[0]->id();
$titleId = (int) $api->search('properties', ['term' => 'dcterms:title'])->getContent()[0]->id();
$templates = $api->search('resource_templates', ['label' => 'REA (verify)'])->getContent();
$template = $templates ? $templates[0] : $api->create('resource_templates', [
    'o:label' => 'REA (verify)',
    'o:resource_class' => ['o:id' => $classId],
    'o:resource_template_property' => [['o:property' => ['o:id' => $titleId], 'o:is_required' => true]],
])->getContent();
$settings->set(\OERManager\Service\GovernanceSettings::REA_TEMPLATE_ID, (int) $template->id());

if (0 === $api->search('items', ['resource_class_id' => $classId, 'limit' => 0])->getTotalResults()) {
    $api->create('items', [
        'o:resource_class' => ['o:id' => $classId],
        'o:resource_template' => ['o:id' => $template->id()],
        'o:site' => [['o:id' => $siteIds[0]]],
        'o:is_public' => false,
        // Markup on purpose: every page that prints the title must escape it.
        'dcterms:title' => [[
            'type' => 'literal',
            'property_id' => $titleId,
            '@value' => 'REA <img src=x onerror="window.oerVerifyXss=1"> (verify)',
        ]],
    ]);
}
printf("sites %d (REA) and %d (other), template %d, class %d\n", $siteIds[0], $siteIds[1], $template->id(), $classId);
