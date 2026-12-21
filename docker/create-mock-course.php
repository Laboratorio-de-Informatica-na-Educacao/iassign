<?php
// Creates a mock "Introdução à Programação Quântica" course (taught by Big Brother) for MDL-84907 backup tests.

define('CLI_SCRIPT', true);

$root = is_dir('/var/www/html/public') ? '/var/www/html/public' : '/var/www/html';
require_once($root . '/config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');

// Run as site admin so Moodle module and file APIs have full permissions.
\core\session\manager::set_user(get_admin());

$shortname = 'MAC0499_PQ';
if ($existing = $DB->get_record('course', ['shortname' => $shortname])) {
    echo "Course {$shortname} already exists (id={$existing->id}).\n";
    exit(0);
}

// Create or fetch a user and enrol them in the course with the requested role.
$ensure_user = function(string $username, string $firstname, string $lastname, string $email) use ($DB, $CFG): stdClass {
    if ($u = $DB->get_record('user', ['username' => $username, 'deleted' => 0])) {
        return $u;
    }
    $user = (object)[
        'auth' => 'manual',
        'confirmed' => 1,
        'mnethostid' => $CFG->mnet_localhost_id,
        'username' => $username,
        'password' => 'Oceania@1984',
        'firstname' => $firstname,
        'lastname' => $lastname,
        'email' => $email,
        'lang' => 'en',
    ];
    $user->id = user_create_user($user, true, false);
    return $DB->get_record('user', ['id' => $user->id], '*', MUST_EXIST);
};

// Build a valid iVProg (.ivph) JSON payload for interactive programming exercises.
$make_ivph = function(array $input, array $output): string {
    return json_encode([
        'testcases' => [['input' => $input, 'output' => $output]],
        'settings_programming_type' => [['name' => 'programming_type', 'value' => 'visual']],
        'settings_data_types' => [
            ['name' => 'integer_data_type', 'value' => 'on'],
            ['name' => 'real_data_type', 'value' => 'on'],
            ['name' => 'text_data_type', 'value' => 'on'],
            ['name' => 'boolean_data_type', 'value' => 'on'],
            ['name' => 'void_data_type', 'value' => 'on'],
        ],
        'settings_commands' => [
            ['name' => 'commands_read', 'value' => 'on'],
            ['name' => 'commands_write', 'value' => 'on'],
            ['name' => 'commands_attribution', 'value' => 'on'],
            ['name' => 'commands_iftrue', 'value' => 'on'],
            ['name' => 'commands_while', 'value' => 'on'],
        ],
        'settings_functions' => [['name' => 'functions_creation', 'value' => 'on']],
        'settings_filter' => [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
};

// Create the course with 4 thematic lessons plus the general section.
$course = create_course((object)[
    'category' => 1,
    'fullname' => 'Introdução à Programação Quântica',
    'shortname' => $shortname,
    'summary' => '<p>Disciplina introdutória sobre qubits, portas quânticas, emaranhamento e algoritmos quânticos, ministrada pelo professor Big Brother.</p>',
    'summaryformat' => FORMAT_HTML,
    'format' => 'topics',
    'numsections' => 4,
    'startdate' => time() - 86400,
    'visible' => 1,
]);

// Name each topic section to mirror a structured university course.
$sections = [
    1 => ['Aula 01: Bits Clássicos vs. Qubits e Esfera de Bloch', '<p>Representação de estados |0&gt;, |1&gt; e superposição linear.</p>'],
    2 => ['Aula 02: Portas Quânticas (X, Z, Hadamard e CNOT)', '<p>Operadores unitários de um e dois qubits em circuitos quânticos.</p>'],
    3 => ['Aula 03: Emaranhamento Quântico e Estados de Bell', '<p>Estados maximamente emaranhados e protocolo de teletransporte.</p>'],
    4 => ['Aula 04: Algoritmos Quânticos (Deutsch-Jozsa e Grover)', '<p>Interferência construtiva e aceleração quadrática na busca.</p>'],
];
foreach ($sections as $num => [$name, $summary]) {
    course_create_sections_if_missing($course, [$num]);
    $sec = $DB->get_record('course_sections', ['course' => $course->id, 'section' => $num], '*', MUST_EXIST);
    course_update_section($course, $sec, (object)[
        'name' => $name,
        'summary' => $summary,
        'summaryformat' => FORMAT_HTML,
    ]);
}

// Create professor Big Brother and students, then enrol them via manual enrolment.
$teacher = $ensure_user('bigbrother', 'Big', 'Brother', 'bigbrother@oceania.edu.br');
$students = [
    $ensure_user('winston', 'Winston', 'Smith', 'winston@oceania.edu.br'),
    $ensure_user('julia', 'Julia', 'Dixon', 'julia@oceania.edu.br'),
    $ensure_user('parsons', 'Tom', 'Parsons', 'parsons@oceania.edu.br'),
];
$teacherrole = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
$studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
enrol_try_internal_enrol($course->id, $teacher->id, $teacherrole->id);
foreach ($students as $st) {
    enrol_try_internal_enrol($course->id, $st->id, $studentrole->id);
}

$fs = get_file_storage();
$adminid = get_admin()->id;

// Helper to add a standard Moodle activity via add_moduleinfo().
$add_mod = function(string $modname, int $section, array $fields) use ($course, $DB): stdClass {
    $module = $DB->get_record('modules', ['name' => $modname], '*', MUST_EXIST);
    $info = (object)array_merge([
        'modulename' => $modname,
        'module' => $module->id,
        'section' => $section,
        'visible' => 1,
        'visibleoncoursepage' => 1,
        'intro' => '',
        'introformat' => FORMAT_HTML,
        'cmidnumber' => '',
        'groupmode' => 0,
        'groupingid' => 0,
    ], $fields);
    return add_moduleinfo($info, $course);
};

// Section 0: general info page and reference URL (forum is created automatically by Moodle).
$add_mod('page', 0, [
    'name' => 'Sobre a disciplina e critérios de avaliação',
    'intro' => '<p>Informações gerais de Introdução à Programação Quântica.</p>',
    'content' => '<p>Docente responsável: Prof. Big Brother. Avaliações compostas por exercícios interativos no iTarefa e Exercício Programa (EP1).</p>',
    'contentformat' => FORMAT_HTML,
    'display' => 5,
    'printintro' => 0,
    'printlastmodified' => 1,
]);
$add_mod('url', 0, [
    'name' => 'Referência: Portas e Circuitos Quânticos (IBM Quantum Learning)',
    'intro' => '<p>Material complementar de consulta.</p>',
    'externalurl' => 'https://learning.quantum.ibm.com/',
    'display' => 0,
]);

// Section 1: lesson page and downloadable text resource stored via File API.
$add_mod('page', 1, [
    'name' => 'Notas de aula: estados |0>, |1> e superposição',
    'intro' => '<p>Resumo da primeira aula.</p>',
    'content' => '<p>Um qubit pode existir em qualquer combinação linear α|0&gt; + β|1&gt; com |α|² + |β|² = 1.</p>',
    'contentformat' => FORMAT_HTML,
    'display' => 5,
    'printintro' => 0,
    'printlastmodified' => 1,
]);

$draft1 = file_get_unused_draft_itemid();
$fs->create_file_from_string([
    'contextid' => context_user::instance($adminid)->id,
    'component' => 'user',
    'filearea' => 'draft',
    'itemid' => $draft1,
    'filepath' => '/',
    'filename' => 'resumo_aula01_qubits.txt',
], "Aula 01 - Qubits\nEstado base |0> = [1, 0]^T\nEstado base |1> = [0, 1]^T\nSuperposicao: |+> = (|0> + |1>) / sqrt(2)\n");
$add_mod('resource', 1, [
    'name' => 'Resumo da Aula 01: Qubits e Esfera de Bloch',
    'intro' => '<p>Arquivo texto com as definições formais da aula.</p>',
    'files' => $draft1,
    'display' => 0,
    'printintro' => 1,
]);

// Section 2: folder with two Python example scripts stored via File API.
$draftfolder = file_get_unused_draft_itemid();
$fs->create_file_from_string([
    'contextid' => context_user::instance($adminid)->id,
    'component' => 'user',
    'filearea' => 'draft',
    'itemid' => $draftfolder,
    'filepath' => '/',
    'filename' => 'porta_hadamard.py',
], "import math\nH = [[1/math.sqrt(2), 1/math.sqrt(2)], [1/math.sqrt(2), -1/math.sqrt(2)]]\nprint('Matriz Hadamard:', H)\n");
$fs->create_file_from_string([
    'contextid' => context_user::instance($adminid)->id,
    'component' => 'user',
    'filearea' => 'draft',
    'itemid' => $draftfolder,
    'filepath' => '/',
    'filename' => 'porta_cnot.py',
], "CNOT = [[1,0,0,0],[0,1,0,0],[0,0,0,1],[0,0,1,0]]\nprint('Matriz CNOT:', CNOT)\n");
$add_mod('folder', 2, [
    'name' => 'Códigos de exemplo: Portas Quânticas em Python',
    'intro' => '<p>Scripts de referência para representar portas unitárias.</p>',
    'files' => $draftfolder,
    'display' => 0,
    'showexpanded' => 1,
    'showdownloadfolder' => 1,
]);

// Section 3: entanglement page and standard Moodle assignment (EP1).
$add_mod('page', 3, [
    'name' => 'Estados de Bell e teletransporte quântico',
    'intro' => '<p>Construção do estado |Φ+&gt; com Hadamard seguida de CNOT.</p>',
    'content' => '<p>Aplicando H no primeiro qubit e CNOT no par |00&gt;, obtemos (|00&gt; + |11&gt;) / √2.</p>',
    'contentformat' => FORMAT_HTML,
    'display' => 5,
    'printintro' => 0,
    'printlastmodified' => 1,
]);
$add_mod('assign', 3, [
    'name' => 'EP1: Simulador de Estados de Bell',
    'intro' => '<p>Implemente a geração dos quatro estados de Bell e descreva as probabilidades de medição.</p>',
    'alwaysshowdescription' => 1,
    'submissiondrafts' => 0,
    'requiresubmissionstatement' => 0,
    'sendnotifications' => 0,
    'sendlatenotifications' => 0,
    'sendstudentnotifications' => 1,
    'duedate' => time() + 14 * 86400,
    'allowsubmissionsfromdate' => time() - 86400,
    'cutoffdate' => 0,
    'gradingduedate' => 0,
    'grade' => 10,
    'teamsubmission' => 0,
    'requireallteammemberssubmit' => 0,
    'blindmarking' => 0,
    'markingworkflow' => 0,
    'markingallocation' => 0,
    'assignsubmission_onlinetext_enabled' => 1,
    'assignsubmission_file_enabled' => 0,
]);

// Section 4: Grover's algorithm resource.
$draft4 = file_get_unused_draft_itemid();
$fs->create_file_from_string([
    'contextid' => context_user::instance($adminid)->id,
    'component' => 'user',
    'filearea' => 'draft',
    'itemid' => $draft4,
    'filepath' => '/',
    'filename' => 'roteiro_algoritmo_grover.txt',
], "Algoritmo de Grover\nNumero otimo de iteracoes: floor((pi / 4) * sqrt(N))\n");
$add_mod('resource', 4, [
    'name' => 'Roteiro da Aula 04: Algoritmo de Busca de Grover',
    'intro' => '<p>Notas de complexidade O(sqrt(N)).</p>',
    'files' => $draft4,
    'display' => 0,
    'printintro' => 1,
]);

// Locate installed HTML5 iVProg and iQuestion iLMs for iAssign blocks.
$ivprog = $DB->get_record_sql("SELECT * FROM {iassign_ilm} WHERE LOWER(name) LIKE '%ivprog%' AND enable = 1 ORDER BY id DESC", [], IGNORE_MULTIPLE);
$iquestion = $DB->get_record_sql("SELECT * FROM {iassign_ilm} WHERE LOWER(name) LIKE '%iquestion%' AND enable = 1 ORDER BY id DESC", [], IGNORE_MULTIPLE);
if (!$ivprog) {
    throw new RuntimeException('Active iVProg iLM not found in {iassign_ilm}.');
}
if (!$iquestion) {
    $iquestion = $ivprog;
}

// Helper to create an iAssign block with statements and real exercise files in mod_iassign/exercise.
$created_statements = [];
$add_iassign_block = function(int $section, string $blockname, string $intro, array $items) use ($add_mod, $DB, $fs, $teacher, &$created_statements): void {
    $now = time();
    $cm = $add_mod('iassign', $section, [
        'name' => $blockname,
        'intro' => $intro,
        'activity_group' => 1,
        'grade' => 10,
        'timeavailable' => $now - 3600,
        'timedue' => $now + 30 * 86400,
        'preventlate' => 0,
        'test' => 0,
        'max_experiment' => 0,
        'group_submission' => 0,
    ]);
    $context = context_module::instance($cm->coursemodule);
    $pos = 1;
    foreach ($items as $item) {
        $stmt = (object)[
            'name' => $item['name'],
            'iassignid' => $cm->instance,
            'type_iassign' => 3,
            'proposition' => $item['proposition'],
            'author_name' => 'Big Brother',
            'author_modified_name' => 'Big Brother',
            'iassign_ilmid' => $item['ilm']->id,
            'file' => '',
            'grade' => 10,
            'timemodified' => $now,
            'timecreated' => $now,
            'timeavailable' => $now - 3600,
            'timedue' => $now + 30 * 86400,
            'preventlate' => 0,
            'test' => 0,
            'special_param1' => 0,
            'position' => $pos++,
            'visible' => 1,
            'max_experiment' => 0,
            'dependency' => '0',
            'automatic_evaluate' => 1,
            'show_answer' => 1,
            'store_all_submissions' => 1,
            'filesid' => '',
        ];
        $stmt->id = $DB->insert_record('iassign_statement', $stmt);

        $stored = $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_iassign',
            'filearea' => 'exercise',
            'itemid' => $stmt->id,
            'filepath' => '/',
            'filename' => $item['filename'],
            'userid' => $teacher->id,
        ], $item['content']);

        $DB->update_record('iassign_statement', (object)[
            'id' => $stmt->id,
            'file' => (string)$stored->get_id(),
            'filesid' => (string)$stored->get_id(),
        ]);
        $created_statements[] = $stmt->id;
    }
};

// Add 3 iAssign blocks across lessons 1, 2, and 4 with real .ivph and .iq exercise files.
$add_iassign_block(1, 'Exercícios 1: Fundamentos de Qubits com iVProg', '<p>Primeira lista interativa de Introdução à Programação Quântica.</p>', [
    [
        'name' => '1.1 Olá Qubit! Imprimir o estado base |0>',
        'proposition' => '<p>Escreva um algoritmo no iVProg que imprima a mensagem <code>|0&gt;</code>.</p>',
        'ilm' => $ivprog,
        'filename' => 'ex1_1_ola_qubit.ivph',
        'content' => $make_ivph([], ['|0>']),
    ],
    [
        'name' => '1.2 Probabilidade de medição |α|² + |β|² = 1',
        'proposition' => '<p>Leia a probabilidade de medir |0&gt; e imprima a probabilidade complementar de medir |1&gt;.</p>',
        'ilm' => $ivprog,
        'filename' => 'ex1_2_probabilidade_medicao.ivph',
        'content' => $make_ivph(['0.25'], ['0.75']),
    ],
]);

$add_iassign_block(2, 'Exercícios 2: Portas Quânticas e Circuitos', '<p>Atividades práticas sobre portas Pauli-X e Hadamard.</p>', [
    [
        'name' => '2.1 Porta Pauli-X (NOT Quântico)',
        'proposition' => '<p>Leia um bit base (0 ou 1) e imprima o estado resultante após aplicar a porta X.</p>',
        'ilm' => $ivprog,
        'filename' => 'ex2_1_porta_pauli_x.ivph',
        'content' => $make_ivph(['0'], ['1']),
    ],
    [
        'name' => '2.2 Quiz rápido: efeito da porta Hadamard',
        'proposition' => '<p>Qual estado resulta da aplicação de Hadamard sobre |0&gt;?</p>',
        'ilm' => $iquestion,
        'filename' => 'ex2_2_hadamard.iq',
        'content' => "IQ-QUESTION\nQual o efeito da porta Hadamard sobre |0>?\nA) |+>\nB) |0>\nANSWER: A\n",
    ],
]);

$add_iassign_block(4, 'Exercícios 3: Busca Quântica de Grover', '<p>Cálculo do número de iterações no algoritmo de Grover.</p>', [
    [
        'name' => '3.1 Número de estados para n qubits (2^n)',
        'proposition' => '<p>Dado o número de qubits n, imprima a dimensão do espaço de Hilbert (2^n).</p>',
        'ilm' => $ivprog,
        'filename' => 'ex3_1_espaco_hilbert.ivph',
        'content' => $make_ivph(['3'], ['8']),
    ],
]);

// Add sample student submissions for Winston and Julia on the first iAssign statement.
$now = time();
$firststmt = $created_statements[0];
foreach ([$students[0], $students[1]] as $idx => $student) {
    $DB->insert_record('iassign_submission', (object)[
        'iassign_statementid' => $firststmt,
        'userid' => $student->id,
        'timecreated' => $now - 600,
        'timemodified' => $now - 600,
        'grade' => $idx === 0 ? 10 : 8,
        'previous_grade' => 0,
        'teacher' => $teacher->id,
        'answer' => json_encode(['code' => 'escreva("|0>")', 'student' => $student->username]),
        'experiment' => 1,
        'status' => 3,
        'authorid' => $student->id,
    ]);
}

rebuild_course_cache($course->id, true);
echo "Mock course created successfully: id={$course->id}, shortname={$course->shortname}, statements=" . count($created_statements) . "\n";
