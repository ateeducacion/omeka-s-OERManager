<?php

namespace OERManager\Service\Ai;

/**
 * Enumera el conjunto ACOTADO de candidatos de una dimensión del currículo para
 * mostrarlos al LLM (ADR-0007: la IA elige de una lista cerrada y devuelve
 * etiquetas, nunca ids, que son específicos de la instalación). Aísla
 * CurriculumSearch (que necesita el ApiManager del core) para que los
 * clasificadores sean testeables en el host.
 *
 * La acotación contextual (RF-014) viaja en $context: ids de los ancestros ya
 * elegidos (etapa, level=curso, about=asignatura), de modo que Saberes/Criterios
 * solo se enumeran entre los hijos de la Asignatura fijada (cascada top-down).
 * Nunca devuelve el árbol completo: cada dimensión queda acotada por su clase y su
 * ancestro.
 *
 * Modelo `cur:` (ADR-0022, TASK-064 rebanada 6). La materia viaja por NOMBRE
 * (`cur:Materia`, único dentro de su etapa, con el sufijo de etapa: «Biología y
 * Geología (ESO)») y siempre junto a la etapa, así que el par (etapa, nombre)
 * identifica una sola materia. Se conserva el nombre y no el id porque el
 * clasificador agrupa por él (cupo por materia y curso, bloques, trazas e
 * informes del conjunto de evaluación): pasar ids cambiaría el clasificador más
 * allá del modelo sin ganar exactitud.
 */
interface TermResolverInterface
{
    /**
     * @param string $dimension 'etapa', 'lrmi:educationalLevel', 'schema:about',
     *   'lrmi:teaches', 'lrmi:assesses' o 'dcterms:relation' (ejes/tags).
     * @param array<string,int|string> $context ids de ancestros ya elegidos.
     *
     * @return array<int,array{id:int,title:string,description:string,block:string}>
     */
    public function listCandidates(string $dimension, array $context = []): array;

    /**
     * Materias (`cur:Materia`) de una etapa (Fase A.2), con los cursos en que
     * existe cada una (TASK-056): delimita la materia sin fijar el curso, pero
     * deja ver a cuál pertenece.
     *
     * @return array<int,array{name:string,id?:int,courses?:list<array{id:int,title:string}>}>
     */
    public function listSubjectFamilies(int $etapaId): array;

    /**
     * Saberes ('lrmi:teaches') o criterios ('lrmi:assesses') vigentes de una
     * materia cruzando todos sus cursos (Fase B/C), con linaje para derivar
     * curso (`cur:curso`) y materia en curso (`cur:materiaCurso`). `title` es el
     * código (`skos:notation`), `description` la `skos:definition` y `block` el
     * bloque de saberes o el bloque competencial.
     *
     * @param int[] $courseIds acota a esos cursos (paso A.3, TASK-056); vacío = todos
     * @return array<int,array{id:int,title:string,notation?:string,description:string,block:string,courseId:int,courseTitle:string,subjectId:int}>
     */
    public function listLeaves(string $dimension, int $etapaId, string $subjectName, array $courseIds = []): array;

    /**
     * The REA's own course and course-subject ids as the classifier's starting
     * point (decision 2026-12-16): the stages, the subject names (`cur:Materia`)
     * and the courses they resolve to in the curriculum. Ids that are not a
     * `cur:Curso` or `cur:MateriaCurso` are ignored. Read only.
     *
     * @param list<int> $courseIds
     * @param list<int> $subjectIds
     * @return array{etapaIds:list<int>, subjectNames:list<string>, courseIds:list<int>}
     */
    public function describeHint(array $courseIds, array $subjectIds): array;
}
