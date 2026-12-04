<?php

declare(strict_types=1);

namespace OERManager\Service\Wizard;

use OERManager\Service\Ai\DeclaredAlignmentResolver;
use OERManager\Service\Content\ElpxDeclaredAlignment;
use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumTerms;
use Omeka\Api\Manager as ApiManager;

/**
 * The curricular anchoring a `.elpx` declares in its `lomloe` iDevice, offered
 * in the wizard's step ③ (TASK-080, RF-020, RF-014).
 *
 * It chains the two pieces TASK-057 and TASK-064 already measured on 52
 * packages: ElpxDeclaredAlignment reads the declaration (knowledge and criteria
 * only, never specific competences) and DeclaredAlignmentResolver resolves it
 * against the catalogue's current `cur:` terms, never inventing a match. This
 * class only turns the resolved ids into the rows step ③ works with: the stage,
 * the courses, the course subjects and each knowledge or criterion with the
 * course subject it hangs from, so the browser can apply one subject at a time.
 *
 * Codes of another curriculum (the state one, another region) stay unresolved
 * and are only counted. The package is untrusted data and the resolution reads
 * the API as the user: any failure means no suggestion, never a failed upload.
 */
final class DeclaredAnchoring
{
    private \Closure $read;
    private \Closure $resolve;
    private \Closure $term;

    /**
     * @param callable(string):?array $read the declaration of a file (ElpxDeclaredAlignment::fromFile)
     * @param callable(array):array $resolve DeclaredAlignmentResolver::resolve
     * @param callable(int):?array $term a term the user can read: title and the ids of its
     *     `cur:etapa`, `cur:curso` and `cur:materiaCurso` edges (0 when absent), or null
     */
    public function __construct(callable $read, callable $resolve, callable $term)
    {
        $this->read = \Closure::fromCallable($read);
        $this->resolve = \Closure::fromCallable($resolve);
        $this->term = \Closure::fromCallable($term);
    }

    /** The real chain, reading the API as the current user (the factory and the container check). */
    public static function forApi(ApiManager $api, CurriculumTerms $terms): self
    {
        return new self(
            [new ElpxDeclaredAlignment(), 'fromFile'],
            [new DeclaredAlignmentResolver($api, $terms), 'resolve'],
            static function (int $id) use ($api): ?array {
                try {
                    $term = $api->read('items', $id)->getContent();
                } catch (\Exception $e) {
                    return null;
                }
                $row = ['title' => (string) $term->displayTitle()];
                foreach ([CurModel::EDGE_ETAPA, CurModel::EDGE_CURSO, CurModel::EDGE_MATERIA_CURSO] as $edge) {
                    $row[$edge] = CurModel::refId($term, $edge);
                }
                return $row;
            }
        );
    }

    /**
     * @return array{
     *     stage: array{id:int,title:string}|null,
     *     courses: list<array{id:int,title:string}>,
     *     subjects: list<array{id:int,title:string,parentTitle:string}>,
     *     teaches: list<array{id:int,title:string,subject:int|null}>,
     *     assesses: list<array{id:int,title:string,subject:int|null}>,
     *     unresolved: int
     * }|null null when the file declares nothing or the declaration cannot be resolved
     */
    public function fromFile(string $path): ?array
    {
        try {
            $declared = ($this->read)($path);
            if (!is_array($declared)) {
                return null;
            }
            $resolved = ($this->resolve)($declared);
        } catch (\Throwable $e) {
            return null;
        }

        $stageId = 0;
        $courses = [];
        foreach ($this->terms($resolved['lrmi:educationalLevel'] ?? []) as $id => $term) {
            $courses[$id] = ['id' => $id, 'title' => $term['title']];
            $stageId = $stageId ?: (int) ($term[CurModel::EDGE_ETAPA] ?? 0);
        }
        $subjects = [];
        foreach ($this->terms($resolved['schema:about'] ?? []) as $id => $term) {
            $courseId = (int) ($term[CurModel::EDGE_CURSO] ?? 0);
            $parent = $courses[$courseId]['title'] ?? ($this->term($courseId)['title'] ?? '');
            $subjects[] = ['id' => $id, 'title' => $term['title'], 'parentTitle' => $parent];
            $stageId = $stageId ?: (int) ($term[CurModel::EDGE_ETAPA] ?? 0);
        }
        $stage = $stageId ? $this->term($stageId) : null;

        return [
            'stage' => null === $stage ? null : ['id' => $stageId, 'title' => $stage['title']],
            'courses' => array_values($courses),
            'subjects' => $subjects,
            'teaches' => $this->leaves($resolved['lrmi:teaches'] ?? []),
            'assesses' => $this->leaves($resolved['lrmi:assesses'] ?? []),
            'unresolved' => count((array) ($resolved['unresolved'] ?? [])),
        ];
    }

    /** @return list<array{id:int,title:string,subject:int|null}> */
    private function leaves(array $ids): array
    {
        $out = [];
        foreach ($this->terms($ids) as $id => $term) {
            $subject = (int) ($term[CurModel::EDGE_MATERIA_CURSO] ?? 0);
            $out[] = ['id' => $id, 'title' => $term['title'], 'subject' => $subject ?: null];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> the readable terms among `$ids`, in order */
    private function terms(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $term = $this->term((int) $id);
            if (null !== $term) {
                $out[(int) $id] = $term;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function term(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $term = ($this->term)($id);
        return is_array($term) && isset($term['title']) ? $term : null;
    }
}
