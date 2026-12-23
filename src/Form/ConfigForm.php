<?php

namespace OERManager\Form;

use Laminas\Form\Form;
use Laminas\InputFilter\InputFilterProviderInterface;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\Llm\LlmSettings;

/**
 * Formulario de configuración del módulo.
 *
 * Desde TASK-029 NO se rinde por el listado de Módulos (`module.ini` pasa a
 * `configurable = false`): lo sirve `IndexController::configAction()` desde el
 * menú lateral, con privilegio ACL propio. El mapeo settings↔POST vive en
 * `Service\ConfigPayload`; aquí solo están los campos.
 *
 * Localización de las raíces (ADR-0006): el propietario fija el item-raíz de
 * ejes temáticos y el conjunto de ítems del currículo (ADR-0022, TASK-064).
 * La conexión LLM (RF-010/ADR-0008) se añade en la entrega 4b (TASK-010).
 */
class ConfigForm extends Form implements InputFilterProviderInterface
{
    /**
     * Ningún campo es obligatorio salvo el CSRF: «vacío» es un estado de diseño,
     * no un error. ADR-0013 lo fija para la gobernanza —si el setting está vacío
     * o el artefacto no existe, el campo degrada a texto libre y la UI lo dice— y
     * CurriculumSearch hace lo mismo con las raíces del currículo. Con PEND-011
     * abierto, además, el vocabulario de licencias TIENE que poder estar vacío.
     *
     * Sin esto, los `Number` de Laminas —obligatorios por defecto— hacen que un
     * módulo recién instalado no pueda guardar su propia configuración.
     *
     * @return array<string,array<string,mixed>>
     */
    public function getInputFilterSpecification(): array
    {
        $spec = [];
        foreach ($this->getElements() as $name => $element) {
            if ('csrf' !== $name) {
                $spec[$name] = ['required' => false];
            }
        }
        return $spec;
    }

    public function init(): void
    {
        $this->add([
            'name' => CurriculumSearch::AXIS_SETTING,
            'type' => 'Number',
            'options' => [
                'label' => 'Item-raíz de ejes temáticos (DefinedTermSet de tags)', // @translate
                'info' => 'ID del item schema:DefinedTermSet de los ejes (dcterms:relation).', // @translate
            ],
            'attributes' => [
                'id' => CurriculumSearch::AXIS_SETTING,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        // Currículo con el modelo cur: (TASK-064, ADR-0022): un solo ajuste, el
        // conjunto de ítems del currículo, por id (ADR-0006). La clase de cada
        // término fija su dimensión: ya no hay literales dcterms:type ni marco.
        $this->add([
            'name' => CurriculumTerms::SCHEME_SETTING,
            'type' => 'Number',
            'options' => [
                'label' => 'Conjunto de ítems del currículo', // @translate
                'info' => 'ID del conjunto «Currículo LOMLOE de Canarias» (su dcterms:identifier acaba en '
                    . 'id/curriculo). Si se deja vacío, se detecta solo.', // @translate
            ],
            'attributes' => [
                'id' => CurriculumTerms::SCHEME_SETTING,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->addGovernanceFields();
        $this->addLlmFields();

        // TASK-029: al salir del listado de Módulos, el CSRF deja de ponerlo
        // Omeka y lo pone el formulario. Va aquí y no en el controlador para
        // que viaje con el formulario allá donde se rinda.
        $this->add([
            'name' => 'csrf',
            'type' => 'Csrf',
            'options' => [
                'csrf_options' => ['timeout' => 3600],
            ],
        ]);
    }

    /**
     * Gobernanza del catálogo (ADR-0013, «sembrar, no poseer»): vocabularios de
     * licencia y tipo de recurso, plantilla REA y titular de derechos por defecto.
     *
     * Todo se identifica por **id, nunca por etiqueta**: las etiquetas cambian con
     * el idioma y con la edición del admin. Dejar un campo vacío no rompe nada —
     * el campo correspondiente degrada a texto libre (patrón de CurriculumSearch).
     */
    private function addGovernanceFields(): void
    {
        $this->add([
            'name' => GovernanceSettings::LICENCE_VOCAB_ID,
            'type' => 'Number',
            'options' => [
                'label' => 'CustomVocab de licencias (dcterms:license)', // @translate
                'info' => 'ID del CustomVocab de tipo URI con las licencias admitidas (URI canónica y '
                    . 'etiqueta). Si se deja vacío, la licencia se edita a mano y no se puede '
                    . 'normalizar.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::LICENCE_VOCAB_ID,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->add([
            'name' => GovernanceSettings::RESOURCE_TYPE_VOCAB_ID,
            'type' => 'Number',
            'options' => [
                'label' => 'CustomVocab de tipos de recurso (lrmi:learningResourceType)', // @translate
                'info' => 'ID del CustomVocab con los tipos de recurso. El módulo NO lo crea: '
                    . 'se apunta al vocabulario que ya exista en la instalación.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::RESOURCE_TYPE_VOCAB_ID,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        // TASK-082, ADR-0038: what the wizard suggests from the file's extension.
        $this->add([
            'name' => GovernanceSettings::RESOURCE_TYPE_EXTENSIONS,
            'type' => 'Textarea',
            'options' => [
                'label' => 'Tipo de recurso sugerido según el fichero', // @translate
                'info' => 'Una línea por tipo: extensiones = tipo, con el tipo escrito igual que en su '
                    . 'vocabulario. Por ejemplo: pdf, odt, docx = Documento. El asistente lo sugiere y quien '
                    . 'propone lo acepta o lo cambia. Vacío: no se sugiere ninguno.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::RESOURCE_TYPE_EXTENSIONS,
                'rows' => 7,
                'maxlength' => 5000,
            ],
        ]);

        $this->add([
            'name' => GovernanceSettings::PUBLISHER_VOCAB_ID,
            'type' => 'Number',
            'options' => [
                'label' => 'CustomVocab de organismos editores (dcterms:publisher)', // @translate
                'info' => 'ID del CustomVocab con los organismos editores admitidos. El módulo NO lo '
                    . 'crea: se apunta al vocabulario que ya exista en la instalación. Si se deja '
                    . 'vacío, el editor se edita a mano.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::PUBLISHER_VOCAB_ID,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->add([
            'name' => GovernanceSettings::REJECT_REASON_VOCAB_ID,
            'type' => 'Number',
            'options' => [
                'label' => 'CustomVocab de motivos de rechazo', // @translate
                'info' => 'ID del CustomVocab de términos con los motivos para rechazar una propuesta. '
                    . 'El módulo NO lo crea. Si se deja vacío, el motivo se escribe a mano.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::REJECT_REASON_VOCAB_ID,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->add([
            'name' => GovernanceSettings::DISCARD_REASON_VOCAB_ID,
            'type' => 'Number',
            'options' => [
                'label' => 'CustomVocab de motivos de descarte', // @translate
                'info' => 'ID del CustomVocab de términos con los motivos para descartar un recurso educativo. '
                    . 'El módulo NO lo crea. Si se deja vacío, el motivo se escribe a mano.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::DISCARD_REASON_VOCAB_ID,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->add([
            'name' => GovernanceSettings::REA_TEMPLATE_ID,
            'type' => 'Number',
            'options' => [
                'label' => 'Plantilla de los recursos educativos (resource_template)', // @translate
                'info' => 'ID de la plantilla propia de los recursos educativos. Sirve para distinguirla de '
                    . 'cualquier otra plantilla al comprobar la integridad: un recurso educativo con otra '
                    . 'plantilla se valida con la regla mínima y se avisa.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::REA_TEMPLATE_ID,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        // TASK-067 (ADR-0023 §1.4): every REA belongs to the REA site.
        $this->add([
            'name' => \OERManager\Service\ReaSite::SETTING,
            'type' => 'Number',
            'options' => [
                'label' => 'Sitio REA (id)', // @translate
                'info' => 'ID del sitio al que pertenece todo recurso educativo y sobre el que el equipo '
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
                    . 'tiene permiso. Un recurso educativo fuera de él se avisa como «Recurso educativo sin sitio REA». '
                    . 'Vacío: el aviso no se evalúa.', // @translate
            ],
            'attributes' => [
                'id' => \OERManager\Service\ReaSite::SETTING,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        // TASK-069 (ADR-0023 §1.5): the unpublished site of the curriculum and the axes.
        $this->add([
            'name' => \OERManager\Service\Curriculum\CurriculumSite::SETTING,
            'type' => 'Number',
            'options' => [
                'label' => 'Sitio Currículo (id)', // @translate
                'info' => 'ID del sitio sin publicar al que pertenecen el currículo y los ejes temáticos, y '
                    . 'sobre el que el equipo tiene permiso. Con IsolatedSites, sin él los curadores y '
                    . 'proponentes no ven el currículo.', // @translate
            ],
            'attributes' => [
                'id' => \OERManager\Service\Curriculum\CurriculumSite::SETTING,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->add([
            'name' => GovernanceSettings::DEFAULT_RIGHTS_HOLDER,
            'type' => 'Text',
            'options' => [
                'label' => 'Titular de derechos por defecto (dcterms:rightsHolder)', // @translate
                'info' => 'Valor que se propone al rellenar la ficha de un recurso educativo.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::DEFAULT_RIGHTS_HOLDER,
                'maxlength' => GovernanceSettings::MAX_RIGHTS_HOLDER_LEN,
            ],
        ]);

        // TASK-077: the licence the wizard proposes when the file declares none.
        $this->add([
            'name' => GovernanceSettings::DEFAULT_LICENCE,
            'type' => 'Url',
            'options' => [
                'label' => 'Licencia por defecto del asistente (URI)', // @translate
                'info' => 'URI de una licencia del vocabulario de licencias. El asistente para '
                    . 'añadir recursos educativos la propone cuando el fichero no declara ninguna. '
                    . 'Vacío: sin licencia por defecto.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::DEFAULT_LICENCE,
                'maxlength' => 500,
            ],
        ]);
    }

    /**
     * Conexión LLM para la catalogación IA-assistida (TASK-010, ADR-0008). La
     * clave API es write-only: no se devuelve en claro al formulario (Module la
     * deja en blanco) y solo se actualiza si se introduce un valor nuevo.
     */
    private function addLlmFields(): void
    {
        $this->add([
            'name' => LlmSettings::ENABLED,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Activar catalogación asistida por IA', // @translate
                'info' => 'Si está desactivada, el re-catalogador manual funciona igual.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::ENABLED],
        ]);

        $this->add([
            'name' => LlmSettings::PROVIDER,
            'type' => 'Select',
            'options' => [
                'label' => 'Proveedor LLM', // @translate
                'value_options' => [
                    LlmSettings::PROVIDER_ANTHROPIC => 'Anthropic (Messages API)',
                    LlmSettings::PROVIDER_OPENAI => 'OpenAI-compatible (local / OpenAI)',
                ],
            ],
            'attributes' => ['id' => LlmSettings::PROVIDER],
        ]);

        $this->add([
            'name' => LlmSettings::BASE_URL,
            'type' => 'Text',
            'options' => [
                'label' => 'Base URL del endpoint', // @translate
                'info' => 'Anthropic: https://api.anthropic.com. OpenAI-compatible: incluye /v1.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::BASE_URL],
        ]);

        $this->add([
            'name' => LlmSettings::MODEL,
            'type' => 'Text',
            'options' => [
                'label' => 'Modelo', // @translate
                'info' => 'Identificador del modelo (p. ej. claude-opus-4-8 o el modelo local).', // @translate
            ],
            'attributes' => ['id' => LlmSettings::MODEL],
        ]);

        $this->add([
            'name' => LlmSettings::API_KEY,
            'type' => 'Password',
            'options' => [
                'label' => 'Clave API', // @translate
                'info' => 'Se guarda cifrada en settings; déjala en blanco para conservar la actual.', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::API_KEY,
                'autocomplete' => 'new-password',
            ],
        ]);

        $this->add([
            'name' => LlmSettings::CONTENT_TOKEN_CAP,
            'type' => 'Number',
            'options' => [
                'label' => 'Tope de tokens del contenido', // @translate
                'info' => 'Máximo de tokens del texto extraído enviado al LLM (≈ chars/4).', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::CONTENT_TOKEN_CAP,
                'min' => 500,
                'step' => 100,
            ],
        ]);

        // Perfil de inferencia compartido (paridad entre proveedores): sin fijarlo,
        // cada proveedor aplica sus defaults y los resultados divergen entre
        // ejecuciones y entre proveedores (ficha destilada y selecciones).
        $this->add([
            'name' => LlmSettings::TEMPERATURE,
            'type' => 'Number',
            'options' => [
                'label' => 'Temperatura (ambos proveedores)', // @translate
                'info' => 'Se envía idéntica en todas las llamadas; 0–0.2 da resultados repetibles en '
                    . 'modelos que la aceptan (p. ej. Haiku 4.5, Sonnet 4.6). OJO: Sonnet 5, Opus 4.6+ '
                    . 'y Fable 5 la RECHAZAN con error 400 — con esos modelos déjala en blanco '
                    . '(= no enviar; ambos proveedores usan su default).', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::TEMPERATURE,
                'min' => 0,
                'max' => 2,
                'step' => 0.1,
            ],
        ]);

        $this->add([
            'name' => LlmSettings::MAX_TOKENS,
            'type' => 'Number',
            'options' => [
                'label' => 'Tope de tokens de la respuesta (max_tokens)', // @translate
                'info' => 'Tope de salida por llamada, idéntico en ambos proveedores. Si el modelo '
                    . 'razona o la ficha es larga y se agota, la respuesta llega truncada.', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::MAX_TOKENS,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        // TASK-068: OpenRouter only (OpenAI-compatible provider).
        $this->add([
            'name' => LlmSettings::REASONING_EFFORT,
            'type' => 'Select',
            'options' => [
                'label' => 'Razonamiento (OpenRouter)', // @translate
                'info' => 'Para los modelos de clasificación y extracción. Un modelo que exige razonamiento '
                    . 'funciona aunque esté desactivado: se le pide con esfuerzo bajo. Con razonamiento, el '
                    . 'tope de tokens sube a 4096 para no cortar la respuesta; cuesta y tarda más.', // @translate
                'value_options' => self::reasoningOptions(),
            ],
            'attributes' => ['id' => LlmSettings::REASONING_EFFORT],
        ]);

        $this->addVisionFields();
        $this->addDecisionFields();
    }

    /**
     * Modelo de decisiones para la selección fina de saberes y criterios
     * (TASK-062, ADR-0021). Jev responde una pregunta sí/no por candidato; se
     * proponen los K más probables de los que alcanzan el umbral. Solo funciona
     * por OpenRouter (misma clave y base URL); si falla, el paso vuelve a la
     * selección con el LLM y la propuesta no se pierde.
     */
    private function addDecisionFields(): void
    {
        $this->add([
            'name' => LlmSettings::DECISION_ENABLED,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Elegir saberes y criterios con el modelo de decisiones (Jev)', // @translate
                'info' => 'Requiere el proveedor OpenAI-compatible con la base URL de OpenRouter '
                    . '(https://openrouter.ai/api/v1) y su clave: el contenido del recurso se envía a '
                    . 'TypeSafe a través de OpenRouter. El LLM sigue delimitando etapa, materia y curso. '
                    . 'Si Jev falla, la selección vuelve al LLM.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::DECISION_ENABLED],
        ]);

        $this->add([
            'name' => LlmSettings::DECISION_MODEL,
            'type' => 'Text',
            'options' => [
                'label' => 'Modelo de decisiones', // @translate
                'info' => 'Identificador en OpenRouter; en blanco, typesafe/jev-1.13.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::DECISION_MODEL],
        ]);

        $this->add([
            'name' => LlmSettings::DECISION_THRESHOLD,
            'type' => 'Number',
            'options' => [
                'label' => 'Umbral de P(sí)', // @translate
                'info' => 'Probabilidad mínima para que un saber o criterio cuente. De los que la '
                    . 'alcanzan salen el curso y los criterios candidatos, aunque no todos se '
                    . 'propongan. Medido: 0.6.', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::DECISION_THRESHOLD,
                'min' => 0.05,
                'max' => 1,
                'step' => 0.05,
            ],
        ]);

        $limits = [
            LlmSettings::DECISION_MAX_TEACHES => [
                'Máximo de saberes propuestos', // @translate
                'Los más probables de los que alcanzan el umbral; 0 = todos. Medido: 4.', // @translate
            ],
            LlmSettings::DECISION_MAX_ASSESSES => [
                'Máximo de criterios propuestos', // @translate
                'Los más probables de los que alcanzan el umbral; 0 = todos. Medido: 3.', // @translate
            ],
        ];
        foreach ($limits as $name => [$label, $info]) {
            $this->add([
                'name' => $name,
                'type' => 'Number',
                'options' => ['label' => $label, 'info' => $info],
                'attributes' => ['id' => $name, 'min' => 0, 'max' => 200, 'step' => 1],
            ]);
        }

        // TASK-068: an LLM re-orders Jev's 20 most likely candidates (off when empty).
        $this->add([
            'name' => LlmSettings::RERANK_MODEL,
            'type' => 'Text',
            'options' => [
                'label' => 'Modelo que reordena las sugerencias de Jev', // @translate
                'info' => 'Opcional; solo con Jev activado. Un modelo capaz (identificador de OpenRouter) lee el '
                    . 'recurso y reordena los 20 saberes y los 20 criterios más probables según Jev; se proponen '
                    . 'los primeros. En blanco, Jev decide solo. Medido en una muestra pequeña: '
                    . 'google/gemini-3.7-flash u openai/gpt-5.6-luna con razonamiento bajo.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::RERANK_MODEL],
        ]);
        $this->add([
            'name' => LlmSettings::RERANK_REASONING_EFFORT,
            'type' => 'Select',
            'options' => [
                'label' => 'Razonamiento del modelo que reordena', // @translate
                'value_options' => self::reasoningOptions(),
            ],
            'attributes' => ['id' => LlmSettings::RERANK_REASONING_EFFORT],
        ]);
    }

    /** @return array<string,string> TASK-068: OpenRouter reasoning efforts */
    private static function reasoningOptions(): array
    {
        return [
            '' => 'Desactivado (se activa solo si el modelo lo exige)', // @translate
            'low' => 'Bajo', // @translate
            'medium' => 'Medio', // @translate
            'high' => 'Alto', // @translate
        ];
    }

    /**
     * Capa de contexto del LLM (ADR-0011): modelo de extracción/destilado barato y
     * visión (top-N imágenes + rescate de PDF escaneado). La visión está APAGADA por
     * defecto por privacidad: al activarla, los binarios de los medios salen hacia un
     * tercero (el proveedor LLM).
     */
    private function addVisionFields(): void
    {
        $this->add([
            'name' => LlmSettings::EXTRACTION_MODEL,
            'type' => 'Text',
            'options' => [
                'label' => 'Modelo de extracción/visión', // @translate
                'info' => 'Modelo barato (vision-capable) para destilar la ficha y describir imágenes; '
                    . 'si se deja en blanco, se reutiliza el modelo del clasificador.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::EXTRACTION_MODEL],
        ]);

        $this->add([
            'name' => LlmSettings::VISION_ENABLED,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Activar visión (imágenes y PDF escaneado)', // @translate
                'info' => 'Envía los binarios de los medios al proveedor LLM. Apagada por defecto '
                    . '(privacidad). Requiere un proveedor/modelo con soporte de visión.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::VISION_ENABLED],
        ]);

        $this->add([
            'name' => LlmSettings::VISION_MAX_IMAGES,
            'type' => 'Number',
            'options' => [
                'label' => 'Máximo de imágenes por recurso', // @translate
                'info' => 'Número de imágenes (las mayores) que se envían a visión por recurso.', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::VISION_MAX_IMAGES,
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $this->add([
            'name' => LlmSettings::VISION_MAX_PDF_BYTES,
            'type' => 'Number',
            'options' => [
                'label' => 'Tope de PDF para visión (bytes)', // @translate
                'info' => 'Tamaño máximo del PDF que se ENVÍA al proveedor como '
                    . 'documento para visión (por defecto 33554432 = 32 MB, el '
                    . 'límite de Anthropic). Es distinto del tope de parseo interno '
                    . '(20 MB, guarda de seguridad, no configurable): un PDF entre '
                    . 'ambos topes se rescata por visión previa confirmación del '
                    . 'curador; por encima de este, no.', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::VISION_MAX_PDF_BYTES,
                'min' => 1,
                'step' => 1,
            ],
        ]);
    }
}
