<?php

// phpcs:disable Generic.Files.LineLength.TooLong -- a help text is one msgid: concatenated, it would not be extracted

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
    /** Group of a stored value that its drop-down does not offer. */
    public const NOT_OFFERED = 'Guardado, pero no disponible'; // @translate

    /** @var array<string,string> what the empty choice of each drop-down says */
    private array $emptyLabels = [];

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

    /**
     * Fills the drop-downs (TASK-092). A stored value that is not offered (the
     * site was deleted, CustomVocab is inactive) is shown in its own group, so
     * the administrator sees it and saving the page does not lose it.
     *
     * @param array<string, array<int|string,string>|null> $choices ConfigChoices::all()
     * @param array<string,mixed> $shown the values the page shows, by setting
     */
    public function offer(array $choices, array $shown): void
    {
        foreach ($choices as $name => $options) {
            $options ??= [];
            $value = is_scalar($shown[$name] ?? null) ? trim((string) $shown[$name]) : '';
            $list = ['' => $this->emptyLabels[$name] ?? ''] + $options;
            if ('' !== $value && !isset($options[$value])) {
                $list['stored'] = ['label' => self::NOT_OFFERED, 'options' => [$value => $value]];
            }
            $this->get($name)->setValueOptions($list);
        }
    }

    /** A drop-down with a search box (Omeka's Chosen); `offer()` fills it. */
    private function addChoice(string $name, string $label, string $info, string $empty): void
    {
        $this->emptyLabels[$name] = $empty;
        $this->add([
            'name' => $name,
            'type' => 'Select',
            'options' => [
                'label' => $label,
                'info' => $info,
                'value_options' => ['' => $empty],
                // The ids are checked on save (ConfigPayload::checkTargets): a stored
                // one that is no longer offered must not block saving the rest.
                'disable_inarray_validator' => true,
            ],
            'attributes' => ['id' => $name, 'class' => 'chosen-select'],
        ]);
    }

    public function init(): void
    {
        $this->addChoice(
            CurriculumSearch::AXIS_SETTING,
            'Temáticas', // @translate
            'La lista de temáticas con la que se etiquetan los recursos educativos. Sin configurar, no se puede elegir ninguna.', // @translate
            'Sin configurar' // @translate
        );

        // Currículo con el modelo cur: (TASK-064, ADR-0022): un solo ajuste, el
        // conjunto de ítems del currículo, por id (ADR-0006). La clase de cada
        // término fija su dimensión: ya no hay literales dcterms:type ni marco.
        $this->addChoice(
            CurriculumTerms::SCHEME_SETTING,
            'Currículo', // @translate
            'El conjunto de ítems con el currículo al que se vinculan los recursos educativos. Solo aparecen los conjuntos reconocidos como currículo. Si hay uno solo, se detecta al guardar.', // @translate
            'Detectar automáticamente' // @translate
        );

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
        $this->addChoice(
            GovernanceSettings::LICENCE_VOCAB_ID,
            'Vocabulario de licencias', // @translate
            'Las licencias que se pueden elegir para un recurso educativo. Solo aparecen los vocabularios de Custom Vocab formados por URI. Sin configurar, la licencia se escribe a mano y no se comprueba.', // @translate
            'Sin configurar' // @translate
        );

        $this->addChoice(
            GovernanceSettings::RESOURCE_TYPE_VOCAB_ID,
            'Vocabulario de tipos de recurso', // @translate
            'Los tipos que se pueden elegir para un recurso educativo (documento, vídeo, juego…). El módulo usa un vocabulario que ya exista en Custom Vocab; no lo crea. Sin configurar, el tipo se escribe a mano.', // @translate
            'Sin configurar' // @translate
        );

        // TASK-082, ADR-0038: what the wizard suggests from the file's extension.
        $this->add([
            'name' => GovernanceSettings::RESOURCE_TYPE_EXTENSIONS,
            'type' => 'Textarea',
            'options' => [
                'label' => 'Tipo de recurso sugerido según el fichero', // @translate
                'info' => 'El tipo que sugiere el asistente según la extensión del fichero. Una línea por tipo, escrito igual que en su vocabulario. Por ejemplo: pdf, odt, docx = Documento. Quien propone lo acepta o lo cambia. Vacío: no se sugiere ninguno.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::RESOURCE_TYPE_EXTENSIONS,
                'rows' => 7,
                'maxlength' => 5000,
            ],
        ]);

        $this->addChoice(
            GovernanceSettings::PUBLISHER_VOCAB_ID,
            'Vocabulario de organismos editores', // @translate
            'Los organismos que pueden figurar como editores de un recurso educativo. Sin configurar, el editor se escribe a mano.', // @translate
            'Sin configurar' // @translate
        );

        $this->addChoice(
            GovernanceSettings::REJECT_REASON_VOCAB_ID,
            'Motivos para rechazar una propuesta', // @translate
            'Los motivos que puede elegir quien rechaza una propuesta. Solo aparecen los vocabularios de Custom Vocab formados por términos sencillos. Sin configurar, el motivo se escribe a mano.', // @translate
            'Sin configurar' // @translate
        );

        $this->addChoice(
            GovernanceSettings::DISCARD_REASON_VOCAB_ID,
            'Motivos para descartar un recurso', // @translate
            'Los motivos que puede elegir quien descarta un recurso educativo. Solo aparecen los vocabularios de Custom Vocab formados por términos sencillos. Sin configurar, el motivo se escribe a mano.', // @translate
            'Sin configurar' // @translate
        );

        // TASK-098, ADR-0040: the module holds no text of its own.
        $this->add([
            'name' => GovernanceSettings::DECLARATION_TEXT,
            'type' => 'Textarea',
            'options' => [
                'label' => 'Declaración responsable', // @translate
                'info' => 'El texto que debe aceptar quien propone un recurso educativo. Admite párrafos, negrita, cursiva, listas y enlaces completos (https:// o mailto:); cualquier otro formato se quita al guardar. En cada recurso propuesto se guarda el texto aceptado, sin negritas ni cursivas. Si lo cambias, las propuestas siguientes aceptan el nuevo; las anteriores conservan el suyo. Vacío: no se pide ninguna declaración.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::DECLARATION_TEXT,
                'rows' => 14,
                'maxlength' => GovernanceSettings::MAX_DECLARATION_LEN,
            ],
        ]);

        // TASK-110, ADR-0050.
        $this->add([
            'name' => GovernanceSettings::MAIL_NOTICES,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Avisar por correo', // @translate
                'info' => 'Avisa al equipo cuando llega una propuesta, y a quien la hizo cuando se rechaza, con el motivo, o se publica. Usa el correo de Omeka: comprueba antes que funciona. Las importaciones no envían avisos.', // @translate
            ],
            'attributes' => ['id' => GovernanceSettings::MAIL_NOTICES],
        ]);

        $this->add([
            'name' => GovernanceSettings::MAIL_TEAM,
            'type' => 'Textarea',
            'options' => [
                'label' => 'Correos que reciben las propuestas', // @translate
                'info' => 'Una dirección por línea, veinte como máximo. Mejor un buzón del equipo que direcciones personales. Las que no son válidas se quitan al guardar. Vacío: nadie recibe aviso de las propuestas.', // @translate
            ],
            'attributes' => ['id' => GovernanceSettings::MAIL_TEAM, 'rows' => 3],
        ]);

        // TASK-112, ADR-0051.
        $this->add([
            'name' => GovernanceSettings::COUNT_USAGE,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Contar aperturas y descargas', // @translate
                'info' => 'Cuenta cuántas veces se abre y se descarga cada recurso educativo publicado, por meses. No guarda quién, ni la dirección IP, ni usa cookies propias. No cuenta a quien lo propuso ni al equipo curador.', // @translate
            ],
            'attributes' => ['id' => GovernanceSettings::COUNT_USAGE],
        ]);

        // TASK-113, ADR-0052.
        $this->add([
            'name' => GovernanceSettings::PUBLICATION_RECORD,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Ofrecer la constancia de publicación', // @translate
                'info' => 'Quien propuso un recurso educativo ya publicado puede imprimir, desde «Mis recursos educativos», una página que dice qué se publicó, cuándo y dónde. No lleva firma ni sello.', // @translate
            ],
            'attributes' => ['id' => GovernanceSettings::PUBLICATION_RECORD],
        ]);

        $this->addChoice(
            GovernanceSettings::REA_TEMPLATE_ID,
            'Plantilla de los recursos educativos', // @translate
            'La plantilla de Omeka que define la ficha de un recurso educativo y sus campos obligatorios. Esos campos se exigen a todos los recursos educativos, aunque lleven otra plantilla: sin ellos no se pueden publicar. Sin configurar, solo se exigen los de la plantilla que lleve cada recurso.', // @translate
            'Sin configurar' // @translate
        );

        // TASK-067 (ADR-0023 §1.4): every REA belongs to the REA site.
        $this->addChoice(
            \OERManager\Service\ReaSite::SETTING,
            'Sitio de los recursos educativos (REA)', // @translate
            'El sitio al que pertenecen todos los recursos educativos y en el que tiene permisos el equipo. Se avisa de cualquier recurso que esté fuera de él. Sin configurar, esa comprobación no se hace.', // @translate
            'Sin configurar' // @translate
        );

        // TASK-069 (ADR-0023 §1.5): the unpublished site of the curriculum and the axes.
        $this->addChoice(
            \OERManager\Service\Curriculum\CurriculumSite::SETTING,
            'Sitio del currículo', // @translate
            'El sitio, sin publicar, al que pertenecen el currículo y las temáticas. Si el módulo IsolatedSites está activo y no se configura, solo los administradores globales verán el currículo.', // @translate
            'Sin configurar' // @translate
        );

        $this->add([
            'name' => GovernanceSettings::DEFAULT_RIGHTS_HOLDER,
            'type' => 'Text',
            'options' => [
                'label' => 'Titular de derechos por defecto', // @translate
                'info' => 'El titular que se propone al rellenar la ficha de un recurso educativo. Vacío: no se propone ninguno.', // @translate
            ],
            'attributes' => [
                'id' => GovernanceSettings::DEFAULT_RIGHTS_HOLDER,
                'maxlength' => GovernanceSettings::MAX_RIGHTS_HOLDER_LEN,
            ],
        ]);

        // TASK-077: the licence the wizard proposes when the file declares none.
        $this->addChoice(
            GovernanceSettings::DEFAULT_LICENCE,
            'Licencia por defecto', // @translate
            'La licencia que propone el asistente cuando el fichero no declara ninguna. Se elige entre las del vocabulario de licencias guardado: si acabas de cambiarlo, guarda primero para ver las suyas.', // @translate
            'Ninguna' // @translate
        );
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
                'info' => 'Una IA propone el currículo de cada recurso y una persona lo revisa. Desactivada, se cataloga a mano igual que siempre.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::ENABLED],
        ]);

        $this->add([
            'name' => LlmSettings::PROVIDER,
            'type' => 'Select',
            'options' => [
                'label' => 'Proveedor de IA', // @translate
                'info' => 'El servicio que recibe el contenido de los recursos. Elige el segundo para OpenRouter, OpenAI o un modelo instalado en un servidor propio.', // @translate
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
                'label' => 'Dirección del servicio', // @translate
                'info' => 'Anthropic: https://api.anthropic.com. OpenRouter: https://openrouter.ai/api/v1. En los demás servicios compatibles con OpenAI, la dirección debe incluir /v1.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::BASE_URL],
        ]);

        $this->add([
            'name' => LlmSettings::MODEL,
            'type' => 'Text',
            'options' => [
                'label' => 'Modelo principal', // @translate
                'info' => 'El modelo que elige el currículo, con el identificador que le da el proveedor (por ejemplo, claude-opus-4-8).', // @translate
            ],
            'attributes' => ['id' => LlmSettings::MODEL],
        ]);

        $this->add([
            'name' => LlmSettings::API_KEY,
            'type' => 'Password',
            'options' => [
                'label' => 'Clave API', // @translate
                'info' => 'La contraseña del servicio de IA. Nunca se muestra después de guardarla: deja el campo en blanco para conservar la actual. Se guarda sin cifrar en la base de datos de Omeka.', // @translate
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
                'label' => 'Texto máximo que se envía (tokens)', // @translate
                'info' => 'Cuánto texto de cada recurso lee la IA. Un token son unos cuatro caracteres. Más texto da más contexto, pero cuesta más.', // @translate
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
                'label' => 'Temperatura', // @translate
                'info' => 'Cuánto varían las respuestas entre una vez y otra. Entre 0 y 0.2, casi nada. Algunos modelos no la admiten y fallan con el error 400 (Sonnet 5, Opus 4.6 y posteriores, Fable 5): con ellos, deja el campo en blanco.', // @translate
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
                'label' => 'Longitud máxima de la respuesta (tokens)', // @translate
                'info' => 'El límite de cada respuesta de la IA. Si es demasiado bajo, la respuesta llega cortada, sobre todo con modelos que razonan.', // @translate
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
                'label' => 'Razonamiento del modelo (solo OpenRouter)', // @translate
                'info' => 'Cuánto piensa el modelo antes de responder. Con razonamiento tarda y cuesta más, y la longitud máxima de la respuesta sube, como mínimo, a 4096 tokens para que no se corte. Un modelo que lo exige lo usa siempre, con esfuerzo bajo.', // @translate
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
                'info' => 'Jev, un modelo especializado, decide qué saberes y criterios encajan; el modelo principal sigue eligiendo etapa, materia y curso. Necesita OpenRouter y su clave: el contenido del recurso se envía a TypeSafe a través de OpenRouter. Si Jev falla, decide el modelo principal.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::DECISION_ENABLED],
        ]);

        $this->add([
            'name' => LlmSettings::DECISION_MODEL,
            'type' => 'Text',
            'options' => [
                'label' => 'Modelo de decisiones', // @translate
                'info' => 'El identificador del modelo en OpenRouter. En blanco se usa typesafe/jev-1.13.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::DECISION_MODEL],
        ]);

        $this->add([
            'name' => LlmSettings::DECISION_THRESHOLD,
            'type' => 'Number',
            'options' => [
                'label' => 'Seguridad mínima de Jev', // @translate
                'info' => 'De 0.05 a 1: lo seguro que debe estar Jev para tener en cuenta un saber o un criterio. Más alto, menos propuestas y más seguras. El valor probado es 0.6.', // @translate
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
                'Se proponen los más seguros. Con 0 se proponen todos los que alcanzan la seguridad mínima. El valor probado es 4.', // @translate
            ],
            LlmSettings::DECISION_MAX_ASSESSES => [
                'Máximo de criterios propuestos', // @translate
                'Se proponen los más seguros. Con 0 se proponen todos los que alcanzan la seguridad mínima. El valor probado es 3.', // @translate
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
                'info' => 'Opcional y solo con Jev activado. Otro modelo de OpenRouter lee el recurso y ordena de nuevo los 20 saberes y los 20 criterios más probables. En blanco, Jev decide solo. En una prueba pequeña funcionaron bien google/gemini-3.7-flash y openai/gpt-5.6-luna con razonamiento bajo.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::RERANK_MODEL],
        ]);
        $this->add([
            'name' => LlmSettings::RERANK_REASONING_EFFORT,
            'type' => 'Select',
            'options' => [
                'label' => 'Razonamiento del modelo que reordena', // @translate
                'info' => 'Cuánto piensa ese modelo antes de ordenar. Solo se usa si has indicado uno en el campo anterior.', // @translate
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
                'label' => 'Modelo para resumir e interpretar imágenes', // @translate
                'info' => 'Un modelo más barato que resume el recurso y describe sus imágenes; para las imágenes debe admitirlas. En blanco se usa el modelo principal.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::EXTRACTION_MODEL],
        ]);

        $this->add([
            'name' => LlmSettings::VISION_ENABLED,
            'type' => 'Checkbox',
            'options' => [
                'label' => 'Enviar imágenes y PDF escaneados a la IA', // @translate
                'info' => 'La IA puede leer así los recursos que casi no tienen texto. Los ficheros salen hacia el proveedor de IA: actívalo solo si está autorizado. El modelo debe admitir imágenes.', // @translate
            ],
            'attributes' => ['id' => LlmSettings::VISION_ENABLED],
        ]);

        $this->add([
            'name' => LlmSettings::VISION_MAX_IMAGES,
            'type' => 'Number',
            'options' => [
                'label' => 'Máximo de imágenes por recurso', // @translate
                'info' => 'Se envían las imágenes de mayor tamaño, hasta este número.', // @translate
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
                'label' => 'Tamaño máximo del PDF que se envía (bytes)', // @translate
                'info' => 'Los PDF escaneados más grandes no se envían a la IA. El valor por defecto, 33554432, son 32 MB, el límite de Anthropic. Si un PDF pasa de 20 MB, se pide confirmación antes de enviarlo.', // @translate
            ],
            'attributes' => [
                'id' => LlmSettings::VISION_MAX_PDF_BYTES,
                'min' => 1,
                'step' => 1,
            ],
        ]);
    }
}
