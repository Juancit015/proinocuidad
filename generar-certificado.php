<?php
/**
 * Emisión de certificados (capacidad emision-certificados).
 *
 * GET público: /generar-certificado.php?nombre&programa&fecha&horas&codigo[&fecha_inicio&lugar&creditos]
 * (parametro legacy `nota` aceptado e ignorado; ya no se imprime en el certificado)
 * Responde con redirect a certificados/<codigo>.pdf.
 *
 * EMISIÓN INDIVIDUAL (agente, sin matrícula ni curso): los mismos parámetros
 * más `clave` (secreto fuera del docroot) y, opcionalmente, el sílabo en la
 * propia petición: `modulo1..6` + `contenido1..6` y `tipo`. Con clave válida
 * el programa no tiene que estar en $PROGRAMAS, `codigo` es opcional (se
 * calcula el correlativo bajo el lock; `sufijo` elige la serie del curso), la
 * ficha se registra en assets/data/certificados.json (queda verificable por
 * código, DNI y nombre) y la respuesta es JSON 200 en vez del redirect. Sin
 * clave el endpoint se comporta exactamente como antes: los módulos se
 * ignoran y no se escribe ninguna ficha.
 *
 * Pipeline (PHP puro; el server no tiene pdftk/qpdf/gs ni python útil):
 *   1) TCPDF+FPDI (alias `pdf`) importan las 2 o 3 páginas de la plantilla editable:
 *      el contenido llega SIN los campos AcroForm (FPDI no arrastra anotaciones),
 *      o sea las cajas quedan limpias.
 *   2) Los 15 valores se dibujan DENTRO de los rects que definen los campos del
 *      AcroForm (lectura del campo por NOMBRE; las coordenadas/nombre quedan en
 *      la tabla CAMPOS de este fichero, medida sobre la plantilla y congelada por
 *      el md5 de la plantilla: si Juan edita la plantilla, el md5 cambia y la
 *      emisión se detiene hasta re-verificar). Nada de texto dibujado a ojo.
 *   3) En la página 2 se tapa el QR de ejemplo de Juan (tapa blanca sobre toda su
 *      huella) y se estampa el QR real (QRCODE,H) apuntando a la página de
 *      verificación con el codigo del alumno.
 *   4) Se escribe certificados/<codigo>.pdf y se redirige al PDF.
 *
 * La plantilla vive fuera del docroot (~/tmp/) y no entra al despliegue; las
 * librerías TCPDF/FPDI se reutilizan del aula. Errores públicos = JSON genérico
 * sin rutas; el detalle va a error_log.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);

$RUTA_DOCROOT   = '/home/guanbhctsy/proinocuidad.com';
$RUTA_BASE_URL  = 'https://proinocuidad.com';
$RUTA_PLANTILLA = '/home/guanbhctsy/tmp/CERTIFICADO-EDITABLE-3P.pdf';
$RUTA_TCPDF     = $RUTA_DOCROOT . '/aula/lib/tcpdf/tcpdf.php';
$RUTA_FPDI      = $RUTA_DOCROOT . '/aula/mod/assign/feedback/editpdf/fpdi/autoload.php';

// md5 de la plantilla editable normalizada (xref único, sin ObjStm; con el QR
// de ejemplo de posición que el script tapa y reemplaza). Si cambia el fichero,
// la emisión se detiene: re-verificar coords/mf5 de CAMPOS.
$PLANTILLA_MD5 = 'e05f0dc0be180fcdbab53ab1dcf6f04c';

// Tamaño de página de la plantilla en puntos (medido sobre el fichero real).
$PAGINA_W = 842.25;
$PAGINA_H = 604.08;

// Coordenadas del QR (página 2), medidas sobre render (design.md):
// huella del ejemplo ≈ x 612–772 pt, y desde abajo 84–242 pt.
// Origen TCPDF: arriba-izquierda.
$QR_TAPA = array('x' => 612, 'y' => 362, 'w' => 162, 'h' => 162);
$QR_RECT = array('x' => 618, 'y' => 366, 'w' => 150, 'h' => 150);

/**
 * Definición de los 15 campos AcroForm de la plantilla.
 * 'rect' en PUNTOS, y medidos DESDE ABAJO (como los /Rect del PDF): [x1, y_abajo, x2, y_arriba].
 * 'multi' = el texto admite varias líneas; 'size'/'min' = tamaño inicial/mínimo de
 * fuente en el ajuste auto; 'lh' = interlineado relativo; 'color' rgb.
 */
$CAMPOS = array(
    // Página 1 (certificado)
    'nombre'       => array('pag' => 1, 'rect' => array(230.0, 372.1, 765.0, 408.1), 'align' => 'C', 'style' => 'B', 'size' => 20,   'min' => 11,  'lh' => 1.25, 'color' => array(15, 15, 15)),
    'programa'     => array('pag' => 1, 'rect' => array(170.0, 258.1, 840.0, 308.1), 'align' => 'C', 'style' => '',  'size' => 15,   'min' => 8,   'lh' => 1.35, 'color' => array(16, 20, 119)),
    'parrafo'      => array('pag' => 1, 'rect' => array(205.0, 196.1, 835.0, 253.1), 'align' => 'C', 'style' => '',  'size' => 12,   'min' => 8,   'lh' => 1.32, 'color' => array(61, 61, 61)),
    'lugar_fecha'  => array('pag' => 1, 'rect' => array(560.0, 151.1, 805.0, 168.1), 'align' => 'R', 'style' => '',  'size' => 12,   'min' => 7,   'lh' => 1.15, 'color' => array(4, 4, 4)),
    // Página 2 (sílabo)
    'modulo1'      => array('pag' => 2, 'rect' => array(46.0,  404.1, 209.0, 454.1), 'align' => 'C', 'style' => '',  'size' => 11.5, 'min' => 7,   'lh' => 1.3,  'color' => array(0, 0, 0)),
    'modulo2'      => array('pag' => 2, 'rect' => array(62.0,  258.1, 193.0, 311.1), 'align' => 'C', 'style' => '',  'size' => 11.5, 'min' => 7,   'lh' => 1.3,  'color' => array(0, 0, 0)),
    'modulo3'      => array('pag' => 2, 'rect' => array(47.0,  128.1, 209.0, 163.1), 'align' => 'C', 'style' => '',  'size' => 11.5, 'min' => 7,   'lh' => 1.3,  'color' => array(0, 0, 0)),
    'contenido1'   => array('pag' => 2, 'rect' => array(235.0, 352.1, 548.0, 492.1), 'align' => 'L', 'style' => '',  'size' => 11,   'min' => 6.5, 'lh' => 1.35, 'color' => array(0, 0, 0)),
    'contenido2'   => array('pag' => 2, 'rect' => array(235.0, 212.1, 548.0, 342.1), 'align' => 'L', 'style' => '',  'size' => 11,   'min' => 6.5, 'lh' => 1.35, 'color' => array(0, 0, 0)),
    'contenido3'   => array('pag' => 2, 'rect' => array(235.0,  74.1, 548.0, 202.1), 'align' => 'L', 'style' => '',  'size' => 11,   'min' => 6.5, 'lh' => 1.35, 'color' => array(0, 0, 0)),
    'horas'        => array('pag' => 2, 'rect' => array(728.0, 514.1, 772.0, 536.1), 'align' => 'C', 'style' => '',  'size' => 14,   'min' => 8,   'lh' => 1.15, 'color' => array(0, 0, 0)),
    'creditos'     => array('pag' => 2, 'rect' => array(728.0, 444.1, 772.0, 466.1), 'align' => 'C', 'style' => '',  'size' => 14,   'min' => 8,   'lh' => 1.15, 'color' => array(0, 0, 0)),
    'registro'     => array('pag' => 2, 'rect' => array(696.0, 365.5, 804.0, 391.5), 'align' => 'C', 'style' => '',  'size' => 8,    'min' => 5,   'lh' => 1.15, 'color' => array(11, 18, 121)),
    // Página 3 (continuación del sílabo): solo si el programa tiene más de 3 módulos.
    // Los rects son los de la página 2; la plantilla de 3 páginas duplica la tabla.
    'modulo4'      => array('pag' => 3, 'rect' => array(46.0,  404.1, 209.0, 454.1), 'align' => 'C', 'style' => '',  'size' => 11.5, 'min' => 7,   'lh' => 1.3,  'color' => array(0, 0, 0)),
    'modulo5'      => array('pag' => 3, 'rect' => array(62.0,  258.1, 193.0, 311.1), 'align' => 'C', 'style' => '',  'size' => 11.5, 'min' => 7,   'lh' => 1.3,  'color' => array(0, 0, 0)),
    'modulo6'      => array('pag' => 3, 'rect' => array(47.0,  128.1, 209.0, 163.1), 'align' => 'C', 'style' => '',  'size' => 11.5, 'min' => 7,   'lh' => 1.3,  'color' => array(0, 0, 0)),
    'contenido4'   => array('pag' => 3, 'rect' => array(235.0, 352.1, 548.0, 492.1), 'align' => 'L', 'style' => '',  'size' => 11,   'min' => 6.5, 'lh' => 1.35, 'color' => array(0, 0, 0)),
    'contenido5'   => array('pag' => 3, 'rect' => array(235.0, 212.1, 548.0, 342.1), 'align' => 'L', 'style' => '',  'size' => 11,   'min' => 6.5, 'lh' => 1.35, 'color' => array(0, 0, 0)),
    'contenido6'   => array('pag' => 3, 'rect' => array(235.0,  74.1, 548.0, 202.1), 'align' => 'L', 'style' => '',  'size' => 11,   'min' => 6.5, 'lh' => 1.35, 'color' => array(0, 0, 0)),
);

// Sílabo por programa. Se elige por los tokens de 'coincide': todos tienen que
// aparecer (sin acentos, en mayúsculas) en el nombre del programa. El orden
// importa solo cuando dos entradas podrían encajar en el mismo nombre.
// Un programa con modulo4..6 usa además la página 3 del reverso.
$PROGRAMAS = array(
    // Diplomado (6 módulos: usa también la página 3)
    'diplomado' => array(
        'coincide' => array('GESTION', 'CALIDAD', 'INOCUIDAD'),
        // La plantilla trae grabado "CURSO ESPECIALIZADO"; el diplomado usa
        // otra línea. Se tapa con blanco y se redibuja (ver composición).
        'tipo' => 'DIPLOMADO ESPECIALIZADO',
        'modulo1' => "Módulo I:\nContexto nacional e internacional",
        'modulo2' => "Módulo II:\nProgramas prerrequisitos",
        'modulo3' => "Módulo III:\nSistema HACCP",
        'modulo4' => "Módulo IV:\nISO 9001 e ISO 22000",
        'modulo5' => "Módulo V:\nBRCGS Food Safety V.9",
        'modulo6' => "Módulo VI:\nAuditoría de sistemas integrados",
        'contenido1' => "• Inocuidad global y cadenas de suministro\n• ETAS y su impacto en salud pública\n• DIGESA, SANIPES, SENASA y COMPIAL\n• Regulación nacional vs. Codex\n• Exigencias para exportación: FDA y UE\n• Principios Generales de Higiene CAC/RCP 1-1969",
        'contenido2' => "• BPM como cimiento de ISO 22000 y BRCGS\n• Infraestructura y diseño higiénico\n• Higiene del personal y capacitación\n• MIP: manejo integrado de plagas\n• Mantenimiento, calibración y agua\n• Prevención de la contaminación cruzada",
        'contenido3' => "• Los 7 principios del HACCP\n• 5 pasos preliminares\n• Análisis de peligros\n• Árbol de decisiones y PCC\n• Límites críticos y vigilancia\n• Verificación y registros",
        'contenido4' => "• Enfoque por procesos\n• Pensamiento basado en riesgos\n• PPR operativos vs. PCC\n• Comunicación en la cadena alimentaria\n• Tendencias 2026",
        'contenido5' => "• Alcance GFSI/BRCGS\n• Requisitos y no conformidades\n• Liderazgo y cultura de inocuidad\n• Plan de seguridad y proveedores\n• Operaciones y control de alérgenos\n• Food Defense y Food Fraud",
        'contenido6' => "• Principios de la auditoría ISO 19011\n• Competencias del auditor\n• Programa y plan de auditoría\n• Muestreo y evidencias\n• No conformidades e informe\n• Acciones correctivas y seguimiento",
    ),
    // Cursos 4 y 6 (mismo temario, dos productos distintos)
    'bpm-poes-haccp' => array(
        'coincide' => array('POES', 'POE', 'HACCP'),
        'modulo1' => "Módulo I:\nInocuidad, peligros y BPM",
        'modulo2' => "Módulo II:\nHigiene y Saneamiento, POES y POE",
        'modulo3' => "Módulo III:\nSistema HACCP y auditoría",
        'contenido1' => "• Introducción a la inocuidad alimentaria\n• Peligros en los alimentos\n• Proyecto y construcción de instalaciones\n• Control de operaciones\n• Higiene y salud del personal",
        'contenido2' => "• POES 1 a 8: agua, superficies, personal\n• Limpieza y desinfección\n• Plan de higiene y saneamiento\n• Verificación y validación\n• POE: reclamos, trazabilidad, mantenimiento\n• Etiquetado e información al consumidor",
        'contenido3' => "• Generalidades del Sistema HACCP\n• 7 principios y 12 pasos\n• Análisis de peligros y medidas de control\n• Determinación de PCC y límites críticos\n• Documentación y registros\n• Auditoría del Sistema HACCP",
    ),
    // Curso 10: HACCP según FSSC 22000
    'haccp-fssc' => array(
        'coincide' => array('FSSC'),
        'modulo1' => "Módulo I:\nFundamentos, ISO 22000 y FSSC 22000",
        'modulo2' => "Módulo II:\nHACCP según ISO 22000 y Codex",
        'contenido1' => "• Generalidades del Sistema HACCP\n• ISO 22000:2018 y pensamiento basado en riesgos\n• Programas prerrequisitos ISO/TS 22002-1\n• FSSC 22000 V6: resumen del esquema\n• Edificios, servicios, equipos y limpieza\n• Control de plagas e higiene personal",
        'contenido2' => "• Definiciones ISO 22000\n• Los 12 pasos del HACCP\n• Análisis de peligros y medidas de control\n• Determinación de PCC y PPR operativos\n• Vigilancia de PCC y PPRO\n• Talleres prácticos",
    ),
    // Curso 5: HACCP DIGESA/SENASA
    'haccp-digesa' => array(
        'coincide' => array('HACCP', 'DIGESA'),
        'modulo1' => "Módulo I:\nFundamentos y marco normativo peruano",
        'modulo2' => "Módulo II:\nDiseño e implementación del HACCP",
        'modulo3' => "Módulo III:\nValidación, certificación y auditoría",
        'contenido1' => "• Inocuidad vs. calidad\n• Los 7 principios del HACCP\n• Rol de DIGESA y SENASA\n• Codex Alimentarius e ISO 22000\n• PPR: BPM, POES y trazabilidad",
        'contenido2' => "• Etapas preliminares y equipo HACCP\n• Descripción del producto y uso esperado\n• Diagrama de flujo y confirmación in situ\n• Análisis de peligros y medidas de control\n• Determinación de PCC: árbol de decisiones\n• Límites críticos, vigilancia y acciones correctivas",
        'contenido3' => "• Validación vs. verificación\n• Auditorías internas y externas\n• Manejo de no conformidades\n• Certificación DIGESA y SENASA\n• Mejora continua y cultura de inocuidad",
    ),
    // Curso 11: auditor interno HACCP
    'auditor-haccp' => array(
        'coincide' => array('AUDITOR', 'INTERNO'),
        'modulo1' => "Módulo I:\nHACCP e introducción a la auditoría",
        'modulo2' => "Módulo II:\nPlaneación y ejecución de la auditoría",
        'modulo3' => "Módulo III:\nHallazgos, informe y seguimiento",
        'contenido1' => "• ¿Qué es el HACCP?\n• Programas prerrequisitos\n• Repaso de 7 principios y 12 pasos\n• Objetivo y tipos de auditoría\n• Principios y competencias del auditor\n• Etapas de la auditoría (PHVA)",
        'contenido2' => "• Gestión del programa de auditoría\n• Riesgos y oportunidades del programa\n• Selección del equipo auditor\n• Plan de auditoría y listas de verificación\n• Reunión de apertura y comunicación\n• Revisión documentaria y entrevistas",
        'contenido3' => "• Verificación in situ y auditoría de PPR\n• Auditoría de los PCC\n• Generación y clasificación de hallazgos\n• Elementos de una no conformidad\n• Reunión de cierre e informe\n• Seguimiento y acciones correctivas",
    ),
    // Curso 2: BPM y prerrequisitos Codex 2022 / ISO 22002-1
    'bpm-codex' => array(
        'coincide' => array('BPM', 'PRERREQUISITOS'),
        'modulo1' => "Módulo I:\nIntroducción a las BPM y prerrequisitos",
        'modulo2' => "Módulo II:\nProgramas prerrequisitos · Parte II",
        'modulo3' => "Módulo III:\nProgramas prerrequisitos · Parte III",
        'contenido1' => "• Definiciones, contaminantes y peligros\n• Tipos de peligros y control\n• PPR: exterior y diseño de procesos\n• Estructura de instalaciones\n• Instalaciones para el personal y servicios",
        'contenido2' => "• Equipos, mantenimiento y calibración\n• Control de contaminación química y física\n• Gestión de plagas y proveedores\n• Recepción, almacenamiento y transporte\n• Trazabilidad y retiro de producto\n• Gestión de alérgenos",
        'contenido3' => "• Personal: formación, higiene y salud\n• Indumentaria y normas de higiene\n• Control de las operaciones\n• Limpieza y saneamiento\n• Actualización Codex 2022 (CXC 1-1969)",
    ),
    // Curso 3: BPM según el Codex Alimentarius (2 sesiones)
    'bpm-codex-alimentarius' => array(
        'coincide' => array('MANUFACTURA', 'CODEX'),
        'modulo1' => "Módulo I:\nFundamentos del Codex y peligros alimentarios",
        'modulo2' => "Módulo II:\nBPM, POES, POE y su relación con el HACCP",
        'contenido1' => "• Cadena alimentaria y grupos que la conforman\n• Definición de peligro: biológico, químico y físico\n• Clasificación de peligros según BRCGS V.9\n• Ubicación y diseño de establecimientos alimentarios\n• Los 4 grupos de las BPM\n• Programa de higiene y saneamiento",
        'contenido2' => "• POES: definición y procedimientos operativos\n• Las POES según la FDA\n• Elaboración del manual POES y sus registros\n• POE: procedimientos operativos estandarizados\n• Programas prerrequisitos (PPR) del Codex\n• HACCP: relación con los PPR y auditoría",
    ),
    // Curso 8: legislación sanitaria
    'legislacion' => array(
        'coincide' => array('LEGISLACION'),
        'modulo1' => "Módulo I:\nAspectos generales y marco nacional",
        'modulo2' => "Módulo II:\nNormativa internacional y talleres",
        'contenido1' => "• Ley de Inocuidad (DL 1062-2008) y reglamento\n• Reglamento sanitario DS 007-98\n• Modificatoria DS 004-2014\n• Alimentos de alto riesgo (RM 624-2015)\n• Norma HACCP (RM 449-2006)\n• Criterios microbiológicos y agua",
        'contenido2' => "• Codex Alimentarius\n• Regulación sanitaria de Estados Unidos\n• Normativas voluntarias\n• Rastreabilidad (RM 106-2023)\n• Talleres prácticos",
    ),
    // Curso 9: higiene y saneamiento (temario único en 3 bloques)
    'higiene-saneamiento' => array(
        'coincide' => array('PROGRAMAS', 'HIGIENE'),
        'modulo1' => "Módulo I:\nFundamentos y control del agua",
        'modulo2' => "Módulo II:\nProgramas operativos",
        'modulo3' => "Módulo III:\nVerificación y documentación",
        'contenido1' => "• Terminología y aspectos regulatorios\n• Importancia de la higiene y saneamiento\n• Control de abastecimiento y suministro de agua\n• Programa y monitoreo de agua",
        'contenido2' => "• Limpieza y desinfección\n• Higiene y salud del personal\n• Gestión de plagas\n• Manejo y disposición de residuos\n• Control de productos químicos",
        'contenido3' => "• Validación de los programas\n• Vigilancia y verificación\n• Gestión documentaria\n• Principales entregables\n• Talleres prácticos",
    ),
);

function json_error(int $status, string $msg): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('success' => false, 'error' => $msg));
    exit;
}

/** Mes en español (uso peruano: setiembre, en minúscula como el resto). */
function mes_es(string $n): string {
    $meses = array(1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
                   'julio', 'agosto', 'setiembre', 'octubre', 'noviembre', 'diciembre');
    $i = (int)$n;
    // Sin la guarda, un mes fuera de rango devolvía un warning y null dentro
    // del párrafo del certificado.
    return isset($meses[$i]) ? $meses[$i] : '';
}

/**
 * Rango legible para el párrafo: "17 al 21 de marzo del 2026" (mismo mes),
 * "30 de marzo al 2 de abril del 2026" (meses distintos) o "21 de marzo del 2026".
 */
function rango_fechas(string $ini, string $fin): string {
    $a = array('g' => (int)substr($ini, 8, 2), 'm' => (int)substr($ini, 5, 2), 'y' => (int)substr($ini, 0, 4));
    $b = array('g' => (int)substr($fin, 8, 2), 'm' => (int)substr($fin, 5, 2), 'y' => (int)substr($fin, 0, 4));
    if ($ini === $fin) {
        return sprintf('%d de %s del %d', $a['g'], mes_es($a['m']), $a['y']);
    }
    if ($a['m'] === $b['m'] && $a['y'] === $b['y']) {
        return sprintf('%d al %d de %s del %d', $a['g'], $b['g'], mes_es($a['m']), $a['y']);
    }
    return sprintf('%d de %s al %d de %s del %d', $a['g'], mes_es($a['m']), $b['g'], mes_es($b['m']), $b['y']);
}

/**
 * Corta $texto en líneas de ancho ≤ $w con la fuente activa: respeta los saltos
 * de línea del valor y reparte las palabras.
 */
function lineas_ajustadas(TCPDF $pdf, string $texto, float $w): array {
    $salida = array();
    foreach (preg_split('/\R/u', $texto) as $parrafo) {
        if (trim($parrafo) === '') { $salida[] = ''; continue; }
        $cur = '';
        foreach (preg_split('/\s+/u', $parrafo) as $palabra) {
            $prueba = ($cur === '') ? $palabra : $cur . ' ' . $palabra;
            if ($pdf->GetStringWidth($prueba) <= $w) {
                $cur = $prueba;
            } else {
                if ($cur !== '') { $salida[] = $cur; }
                if ($pdf->GetStringWidth($palabra) > $w) {
                    // Una palabra más ancha que el rect no se partía nunca: el
                    // tamaño bajaba hasta el mínimo y se dibujaba igual, fuera
                    // del rect. Se corta por caracteres.
                    $trozo = '';
                    foreach (preg_split('//u', $palabra, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                        if ($pdf->GetStringWidth($trozo . $ch) <= $w) {
                            $trozo .= $ch;
                        } else {
                            if ($trozo !== '') { $salida[] = $trozo; }
                            $trozo = $ch;
                        }
                    }
                    $cur = $trozo;
                } else {
                    $cur = $palabra;
                }
            }
        }
        if ($cur !== '') { $salida[] = $cur; }
    }
    return $salida;
}

/**
 * Dibuja el valor de un campo dentro del rect definido en $CAMPOS:
 * ajusta el tamaño hacia abajo hasta que quepa (ancho y alto) y alinea.
 */
function dibuja_campo(TCPDF $pdf, array $def, string $valor, float $pagH): void {
    list($x1, $yAbajo, $x2, $yArriba) = $def['rect'];
    $x   = $x1 + 2.0;
    $w   = max(2.0, $x2 - $x1 - 4.0);
    $h   = $yArriba - $yAbajo;
    $yTop = $pagH - $yArriba;

    $size = $def['size'];
    $pdf->SetTextColor($def['color'][0], $def['color'][1], $def['color'][2]);

    $lineas = null;
    for (;;) {
        $pdf->SetFont('helvetica', $def['style'], $size);
        $lineas = lineas_ajustadas($pdf, $valor, $w);
        $altoUsado = count($lineas) * $size * $def['lh'];
        if ($size <= $def['min'] || ($altoUsado <= $h && max_strlen_linea($pdf, $lineas) <= $w)) {
            break;
        }
        $size -= 0.5;
    }

    $altoLinea = $size * $def['lh'];
    if (count($lineas) === 1) {
        // una sola línea: centrada verticalmente dentro del rect
        $y = $yTop + max(0, ($h - $altoLinea) / 2);
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $altoLinea, trim($lineas[0]), 0, 1, $def['align']);
        return;
    }
    // varias líneas: pegadas al tope del rect, como el render del AcroForm
    $y = $yTop;
    foreach ($lineas as $linea) {
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $altoLinea, $linea, 0, 1, $def['align']);
        $y += $altoLinea;
    }
}

function max_strlen_linea(TCPDF $pdf, array $lineas): float {
    $max = 0.0;
    foreach ($lineas as $l) {
        $w = $pdf->GetStringWidth($l);
        if ($w > $max) { $max = $w; }
    }
    return $max;
}

/* ------------------------------------------------------------------ */
/* Fichas de verificación (solo emisión individual con clave)          */
/* ------------------------------------------------------------------ */

/** Parámetro de texto con tope de longitud (los del sílabo no están en $limites). */
function texto_param(string $k, int $max): string {
    if (!isset($_GET[$k])) { return ''; }
    if (!is_string($_GET[$k])) { json_error(400, 'Parametro invalido: ' . $k . '.'); }
    $v = trim($_GET[$k]);
    if (mb_strlen($v) > $max) { json_error(400, 'Parametro demasiado largo: ' . $k . '.'); }
    return $v;
}

/**
 * Sílabo enviado en la petición (solo con clave válida).
 *
 * Devuelve null si no hay módulos, para que siga mandando la tabla
 * $PROGRAMAS. Sin huecos: la plantilla imprime las filas de forma consecutiva
 * y un módulo 1 + módulo 3 dejaría la segunda casilla vacía.
 */
function silabo_de_parametros(): ?array {
    $s = array('coincide' => array());
    for ($i = 1; $i <= 6; $i++) {
        $m = texto_param('modulo' . $i, 120);
        $c = texto_param('contenido' . $i, 1500);
        if ($m === '' && $c === '') { continue; }
        if ($m === '' || $c === '') {
            json_error(400, 'El modulo' . $i . ' necesita modulo y contenido.');
        }
        if ($i > 1 && !isset($s['modulo' . ($i - 1)])) {
            json_error(400, 'Los modulos tienen que ir sin huecos: falta modulo' . ($i - 1) . '.');
        }
        $s['modulo' . $i] = $m;
        $s['contenido' . $i] = $c;
    }
    if (!isset($s['modulo1'])) { return null; }

    $tipo = texto_param('tipo', 40);
    if ($tipo !== '') {
        if (!in_array($tipo, array('CURSO ESPECIALIZADO', 'DIPLOMADO ESPECIALIZADO'), true)) {
            json_error(400, 'El tipo solo puede ser CURSO ESPECIALIZADO o DIPLOMADO ESPECIALIZADO.');
        }
        $s['tipo'] = $tipo;
    }
    return $s;
}

/** Nombre normalizado igual que la página de verificación y classes/fichas.php. */
function nombre_normalizado(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, array(
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i',
        'ò' => 'o', 'ù' => 'u', 'â' => 'a', 'ê' => 'e', 'ô' => 'o',
    ));
    $s = preg_replace('/[\x{0300}-\x{036f}]/u', '', $s);
    return preg_replace('/\s+/u', ' ', $s);
}

/** Sufijo de curso del código (NNN-AAAA-MM-INI-SUFIJO → SUFIJO). */
function sufijo_codigo(string $codigo): string {
    return preg_match('/-([^-]+)$/', $codigo, $m) ? $m[1] : '';
}

/** Iniciales del alumno para el código: nombre + dos apellidos, máximo 3. */
function iniciales_de(string $nombre): string {
    // Partículas y conjunciones no aportan: "Luis de la Cruz" debe dar "LDC".
    $particulas = array('de', 'del', 'la', 'las', 'los', 'y', 'e', 'da', 'das', 'do', 'dos');
    $palabras = array_values(array_filter(preg_split('/\s+/u', trim($nombre)), function ($p) use ($particulas) {
        return $p !== '' && !in_array(mb_strtolower($p), $particulas, true);
    }));
    if (!$palabras) { return 'XX'; }
    $ini = mb_substr($palabras[0], 0, 1);
    foreach (array_slice($palabras, -2) as $p) {
        $ini .= mb_substr($p, 0, 1);
    }
    return mb_strtoupper(mb_substr($ini, 0, 3));
}

/**
 * Código para la emisión individual: NNN-AAAA-MM-INI-SUFIJO, con el mismo
 * correlativo global que usa el plugin (fichas + PDFs en disco).
 *
 * Sin sufijo explícito se toma el de una ficha del mismo programa, para que
 * una emisión individual caiga en la serie del curso y no en una inventada.
 * Se llama con el lock del directorio de salida ya tomado.
 */
function codigo_nuevo(string $rutaFichas, string $dirPdf, string $nombre, string $programa,
                       string $fecha, string $sufijo): string {
    $fichas = fichas_leer($rutaFichas);
    if ($sufijo === '') {
        foreach (array_reverse($fichas) as $f) {
            if (($f['programa'] ?? '') === $programa) {
                $sufijo = sufijo_codigo((string)($f['codigo'] ?? ''));
                if ($sufijo !== '') { break; }
            }
        }
    }
    if ($sufijo === '') {
        json_error(422, 'Falta el sufijo del curso: envia sufijo (2 a 10 letras, por ejemplo CAIH).');
    }
    $max = 0;
    foreach ($fichas as $f) {
        if (preg_match('/^(\d{3,4})-/u', (string)($f['codigo'] ?? ''), $m)) {
            $max = max($max, (int)$m[1]);
        }
    }
    foreach (glob($dirPdf . '/*.pdf') ?: array() as $pdf) {
        if (preg_match('/^(\d{3,4})-/u', basename($pdf, '.pdf'), $m)) {
            $max = max($max, (int)$m[1]);
        }
    }
    return sprintf('%03d', $max + 1) . '-' . substr($fecha, 0, 7) . '-' . iniciales_de($nombre) . '-' . $sufijo;
}

/**
 * Lee certificados.json en modo estricto: un archivo ilegible lanza en vez de
 * devolver [], porque fichas_agregar() lo reescribiría con una sola ficha y
 * borraría las demás.
 */
function fichas_leer(string $ruta): array {
    if (!is_file($ruta)) { return array(); }
    $crudo = @file_get_contents($ruta);
    if ($crudo === false || $crudo === '') {
        throw new RuntimeException('certificados.json vacio o ilegible');
    }
    $datos = json_decode($crudo, true);
    if (!is_array($datos)) {
        throw new RuntimeException('certificados.json no es JSON valido');
    }
    return $datos;
}

/**
 * Ficha de esta persona para este programa, si ya existe. Misma regla que
 * fichas::existe() del plugin: el nombre del programa puede estar redactado
 * distinto entre la emisión del aula y la individual, así que además se
 * compara el sufijo del código, que identifica el curso.
 */
function ficha_de_persona(array $fichas, string $nombreNorm, string $programa, string $sufijo): ?array {
    $suf = strtoupper(trim($sufijo));
    foreach ($fichas as $f) {
        if (($f['nombre_normalizado'] ?? '') !== $nombreNorm) { continue; }
        if (($f['programa'] ?? '') === $programa) { return $f; }
        $codigo = strtoupper(preg_replace('/\s+/', '', (string)($f['codigo'] ?? '')));
        if ($suf === '' || $codigo === '') { return $f; }
        if (substr($codigo, -strlen('-' . $suf)) === '-' . $suf) { return $f; }
        if (strpos($codigo, $suf . '-') === 0) { return $f; }
    }
    return null;
}

/**
 * Añade una ficha con bloqueo y rename atómico (misma mecánica que el plugin:
 * sin el lock, dos emisiones simultáneas se pisan y un JSON truncado deja la
 * página de verificación vacía).
 *
 * @return string 'agregada' (alta nueva) | 'existente' (el código ya estaba)
 */
function fichas_agregar(string $ruta, array $ficha): string {
    $dir = dirname($ruta);
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('directorio de fichas no escribible');
    }
    $lock = @fopen($ruta . '.lock', 'c');
    if (!$lock) { throw new RuntimeException('no se pudo abrir el lock de fichas'); }
    if (!flock($lock, LOCK_EX)) { fclose($lock); throw new RuntimeException('no se pudo bloquear el JSON'); }

    try {
        $datos = fichas_leer($ruta);
        foreach ($datos as $f) {
            if (($f['codigo'] ?? '') === $ficha['codigo']) { return 'existente'; }
        }
        // Duplicado de persona comprobado DENTRO del lock; el chequeo previo
        // queda fuera y dos peticiones concurrentes podían pasar las dos.
        $prev = ficha_de_persona($datos, $ficha['nombre_normalizado'], $ficha['programa'], sufijo_codigo($ficha['codigo']));
        if ($prev !== null) {
            throw new RuntimeException('duplicado:' . ($prev['codigo'] ?? ''));
        }
        if (is_file($ruta)) { @copy($ruta, $ruta . '.bak'); }

        $datos[] = $ficha;
        $json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false) { throw new RuntimeException('json_encode fallo'); }
        $tmp = $ruta . '.tmp' . getmypid();
        if (file_put_contents($tmp, $json . "\n") === false) {
            throw new RuntimeException('no se pudo escribir el temporal');
        }
        if (!rename($tmp, $ruta)) {
            @unlink($tmp);
            throw new RuntimeException('rename fallo');
        }
        return 'agregada';
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Ficha en el orden de claves que usa el plugin (bytes idénticos al JSON). */
function ficha_nueva(array $d): array {
    return array(
        'codigo'             => $d['codigo'],
        'nombre'             => $d['nombre'],
        'nombre_normalizado' => $d['nombre_normalizado'],
        'dni_original'       => $d['dni_original'],
        'dni_normalizado'    => $d['dni_normalizado'],
        'programa'           => $d['programa'],
        'fecha_inicio'       => $d['fecha_inicio'],
        'fecha_termino'      => $d['fecha_termino'],
        'horas'              => $d['horas'],
        'estado'             => 'VÁLIDO',
        'certificado_url'    => $d['base'] . '/certificados/' . $d['codigo'] . '.pdf',
    );
}

/** Respuesta de la emisión individual: el agente puede leerla sin seguir el 302. */
function respuesta_ficha(string $estado, string $codigo, string $base): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array(
        'success'      => true,
        'codigo'       => $codigo,
        'pdf'          => $base . '/certificados/' . $codigo . '.pdf',
        'ficha'        => $estado,
        'verificacion' => $base . '/verifica-tu-certificado.html?codigo=' . rawurlencode($codigo),
    ), JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------------------------------------------ */
/* Parámetros y validación (guardas)                                   */
/* ------------------------------------------------------------------ */

// Un parámetro repetido (?nombre[]=x) llega como array y revienta trim() con un
// fatal sin JSON. Se exige escalar y se acota la longitud: el PDF no puede
// crecer sin límite porque alguien mande un nombre de 10.000 caracteres.
$limites = array(
    'nombre' => 120, 'programa' => 300, 'fecha' => 10, 'fecha_inicio' => 10,
    'horas' => 6, 'codigo' => 60, 'creditos' => 4, 'nota' => 6, 'lugar' => 80,
    'dni' => 20,
);
$param = function (string $k, string $def = '') use ($limites): string {
    if (!isset($_GET[$k])) { return $def; }
    if (!is_string($_GET[$k])) { json_error(400, 'Parametro invalido: ' . $k . '.'); }
    $v = trim($_GET[$k]);
    if (isset($limites[$k]) && mb_strlen($v) > $limites[$k]) {
        json_error(400, 'Parametro demasiado largo: ' . $k . '.');
    }
    return $v;
};

$pNombre   = $param('nombre');
$pPrograma = $param('programa');
$pFecha    = $param('fecha');
$pHoras    = $param('horas');
$pCodigo   = $param('codigo');
$pIni      = $param('fecha_inicio');
$pLugar    = $param('lugar', 'Trujillo');
// $pNota (legacy): aceptado e ignorado; la nota ya no se imprime en el certificado.
$pCred     = $param('creditos', '2');
$pDni      = $param('dni');

// Emisión individual (agente) por clave. El secreto vive FUERA del docroot,
// junto a las credenciales del formulario: si el archivo no existe, el modo
// privilegiado queda apagado y el endpoint hace lo de siempre.
$CLAVE_RUTA = '/home/guanbhctsy/datos-formularios/credenciales-certificados.php';
$pClave = '';
$claveOk = false;
// La clave viaja mejor en la cabecera X-Clave que en la URL: los logs del
// servidor guardan la query string entera.
if (isset($_SERVER['HTTP_X_CLAVE']) && is_string($_SERVER['HTTP_X_CLAVE'])) {
    $pClave = trim($_SERVER['HTTP_X_CLAVE']);
}
if (isset($_GET['clave'])) {
    if (!is_string($_GET['clave']) || strlen($_GET['clave']) > 200) {
        json_error(400, 'Parametro invalido: clave.');
    }
    $pClave = trim($_GET['clave']);
}
if (strlen($pClave) > 200) {
    json_error(400, 'Parametro invalido: clave.');
}
if ($pClave !== '') {
    $esperada = is_file($CLAVE_RUTA) ? @include $CLAVE_RUTA : '';
    if (is_string($esperada) && $esperada !== '' && hash_equals($esperada, $pClave)) {
        $claveOk = true;
    } else {
        // Sin datos personales en el log: interesa ver intentos de fuerza bruta.
        error_log('[certificados] clave invalida desde ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        json_error(403, 'La clave no es valida.');
    }
}

foreach (array('nombre' => $pNombre, 'programa' => $pPrograma, 'fecha' => $pFecha, 'horas' => $pHoras) as $k => $v) {
    if ($v === '') {
        json_error(400, 'Falta el parametro ' . $k . '.');
    }
}
// Con clave el código es opcional: se calcula bajo el lock (correlativo +
// iniciales + sufijo), así dos emisiones simultáneas no eligen el mismo.
if ($pCodigo === '' && !$claveOk) {
    json_error(400, 'Falta el parametro codigo.');
}
if ($pCodigo !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,60}$/', $pCodigo)) {
    json_error(400, 'El codigo es invalido.');
}
$pSufijo = strtoupper(texto_param('sufijo', 10));
if ($pSufijo !== '' && !preg_match('/^[A-Z0-9]{2,10}$/', $pSufijo)) {
    json_error(400, 'El sufijo es invalido (2 a 10 letras o digitos).');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pFecha) || !checkdate((int)substr($pFecha, 5, 2), (int)substr($pFecha, 8, 2), (int)substr($pFecha, 0, 4))) {
    json_error(400, 'La fecha es invalida (formato AAAA-MM-DD).');
}
if ($pIni !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pIni)
        || !checkdate((int)substr($pIni, 5, 2), (int)substr($pIni, 8, 2), (int)substr($pIni, 0, 4)))) {
    // Solo se comprobaba el formato: "2026-13-40" pasaba y mktime lo
    // normalizaba a otra fecha, que acababa impresa en el párrafo.
    json_error(400, 'La fecha de inicio es invalida (formato AAAA-MM-DD).');
}

// Período por defecto: 45 días antes de la fecha de emisión. Con una semana,
// el diplomado de 384 horas académicas quedaba en 48 h por día; 45 días lo
// deja en 8,5 h diarias y sirve igual para los cursos de 40 h.
$tsFin = mktime(12, 0, 0, (int)substr($pFecha, 5, 2), (int)substr($pFecha, 8, 2), (int)substr($pFecha, 0, 4));
$tsIni = ($pIni === '')
    ? strtotime('-45 days', $tsFin)
    : mktime(12, 0, 0, (int)substr($pIni, 5, 2), (int)substr($pIni, 8, 2), (int)substr($pIni, 0, 4));
$fechaIni = date('Y-m-d', $tsIni);

// Mapa de programa: normalizar sin acentos en MAYUSCULAS y buscar un registro
// cuyos tokens 'coincide' aparezcan todos en el nombre del programa.
$norm = strtr(mb_strtoupper($pPrograma), array('Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U'));
$silabo = $claveOk ? silabo_de_parametros() : null;
if ($silabo === null) {
    foreach ($PROGRAMAS as $pr) {
        $ok = true;
        foreach ($pr['coincide'] as $tok) {
            if (mb_strpos($norm, $tok) === false) { $ok = false; break; }
        }
        if ($ok) { $silabo = $pr; break; }
    }
}
if ($silabo === null) {
    // El sílabo (página 2) solo existe para programas configurados: sin config
    // no se emite un certificado con un sílabo que no es el suyo. En la emisión
    // individual el sílabo puede venir en la petición (modulo1/contenido1...).
    json_error(422, $claveOk
        ? 'El programa no coincide con un silabo configurado: envia modulo1..6 y contenido1..6.'
        : 'El programa no tiene silabo configurado para el certificado.');
}

$mesFin  = (int)substr($pFecha, 5, 2);
$anioFin = (int)substr($pFecha, 0, 4);

// Texto guía del párrafo: misma frase que trae la plantilla por defecto
// (fuente única de verdad de los datos del certificado).
$parrafo = sprintf(
    'Organizado por Proinocuidad Consultoría y Capacitación Alimentaria E.I.R.L., en el período del %s, con una duración de %s horas académicas.',
    rango_fechas($fechaIni, $pFecha),
    $pHoras
);

/* ------------------------------------------------------------------ */
/* Guardas de plantilla y librerías                                    */
/* ------------------------------------------------------------------ */

if (md5_file($RUTA_PLANTILLA) !== $PLANTILLA_MD5) {
    error_log('[certificados] La plantilla en ' . $RUTA_PLANTILLA . ' no coincide con el md5 registrado; no se emite.');
    json_error(500, 'Error interno generando el certificado.');
}

if (!is_file($RUTA_TCPDF) || !is_file($RUTA_FPDI)) {
    error_log('[certificados] Faltan las librerias TCPDF/FPDI en ' . $RUTA_TCPDF . ' / ' . $RUTA_FPDI);
    json_error(500, 'Error interno generando el certificado.');
}
require_once($RUTA_TCPDF);
require_once($RUTA_FPDI);
if (!class_exists('pdf')) {
    class_alias('TCPDF', 'pdf');
}

/* ------------------------------------------------------------------ */
/* Valores por campo (15): recibidos / derivados                       */
/* ------------------------------------------------------------------ */

$valores = array(
    // Página 1 (certificado)
    'nombre'       => $pNombre,
    'programa'     => $pPrograma,
    'parrafo'      => $parrafo,
    'lugar_fecha'  => $pLugar . ', ' . mes_es($mesFin) . ' del ' . $anioFin,
    // Página 2 (sílabo): se añaden abajo solo los módulos que el programa tenga.
    'horas'        => $pHoras,
    'creditos'     => $pCred,
    'registro'     => $pCodigo,
);

// Módulos del reverso: solo los que el programa tenga. Un curso de 2 módulos
// deja la fila 3 vacía; uno de 6 usa además la página 3.
foreach (array('modulo1', 'modulo2', 'modulo3', 'contenido1', 'contenido2', 'contenido3',
               'modulo4', 'modulo5', 'modulo6', 'contenido4', 'contenido5', 'contenido6') as $k) {
    if (!empty($silabo[$k])) {
        $valores[$k] = $silabo[$k];
    }
}

/* ------------------------------------------------------------------ */
/* Ficha de verificación: una por persona y programa (solo con clave)  */
/* ------------------------------------------------------------------ */

$rutaFichas = $RUTA_DOCROOT . '/assets/data/certificados.json';
$nombreNorm = nombre_normalizado($pNombre);

/* ------------------------------------------------------------------ */
/* Reserva del código: lock y 409 antes de componer                    */
/* ------------------------------------------------------------------ */

$dirSalida = $RUTA_DOCROOT . '/certificados';
if (!is_dir($dirSalida)) {
    @mkdir($dirSalida, 0755, true);
}

// La comprobación y la publicación tienen que ser atómicas. Sin el lock, dos
// peticiones con el mismo código pasaban las dos el is_file (aún no había
// archivo), componían y la segunda pisaba el PDF de la primera: el 409 no
// protegía nada bajo concurrencia.
$lock = @fopen($dirSalida . '/.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX)) {
    error_log('[certificados] No se pudo bloquear la salida (codigo ' . $pCodigo . ')');
    json_error(500, 'Error interno generando el certificado.');
}

// Emisión individual sin código: se calcula aquí, con el lock ya tomado, para
// que dos peticiones simultáneas no elijan el mismo correlativo.
if ($claveOk && $pCodigo === '') {
    try {
        $pCodigo = codigo_nuevo($rutaFichas, $dirSalida, $pNombre, $pPrograma, $pFecha, $pSufijo);
    } catch (Throwable $e) {
        error_log('[certificados] No se pudo calcular el codigo: ' . $e->getMessage());
        json_error(500, 'Error interno generando el certificado.');
    }
}
// $valores se armó antes de calcular el código automático: sin esta línea el
// reverso salía con la casilla REGISTRO vacía aunque el nombre del PDF ya lo
// llevara (el QR sí, porque se dibuja después).
$valores['registro'] = $pCodigo;

$sufijo = sufijo_codigo($pCodigo);
$salida = $dirSalida . '/' . $pCodigo . '.pdf';

$fichaDatos = array(
    'codigo'             => $pCodigo,
    'nombre'             => $pNombre,
    'nombre_normalizado' => $nombreNorm,
    'dni_original'       => $pDni,
    'dni_normalizado'    => preg_replace('/\D+/', '', $pDni),
    'programa'           => $pPrograma,
    'fecha_inicio'       => $fechaIni,
    'fecha_termino'      => $pFecha,
    'horas'              => $pHoras,
    'base'               => $RUTA_BASE_URL,
);

if ($claveOk) {
    // Se comprueba antes de componer: sin esto, una segunda emisión de la misma
    // persona crearía otro PDF con otro código que nunca entraría al JSON, y la
    // página de verificación seguiría mostrando el anterior.
    try {
        $previa = ficha_de_persona(fichas_leer($rutaFichas), $nombreNorm, $pPrograma, $sufijo);
    } catch (Throwable $e) {
        error_log('[certificados] No se pudo leer el JSON de fichas: ' . $e->getMessage());
        json_error(500, 'Error interno generando el certificado.');
    }
    if ($previa !== null && ($previa['codigo'] ?? '') !== $pCodigo) {
        json_error(409, 'Ya existe un certificado de ' . $pNombre
            . ' para este programa (codigo ' . ($previa['codigo'] ?? '') . ').');
    }
}

// Un certificado ya emitido no se regenera. Sin esta guarda, cualquiera que
// conozca un código (los códigos son públicos en certificados.json) podía
// pedir el mismo código con otro nombre y pisar el PDF legítimo. Va antes de
// componer para que un código existente no gaste TCPDF.
if (is_file($salida)) {
    if ($claveOk) {
        // El PDF ya está: lo único que puede faltar es la ficha (un intento
        // anterior murió entre la generación y el alta). No se regenera.
        try {
            $estado = fichas_agregar($rutaFichas, ficha_nueva($fichaDatos));
        } catch (Throwable $e) {
            $motivo = $e->getMessage();
            error_log('[certificados] No se pudo registrar la ficha (' . $pCodigo . '): ' . $motivo);
            if (strpos($motivo, 'duplicado:') === 0) {
                json_error(409, 'Ya existe un certificado de esta persona para este programa (codigo '
                    . substr($motivo, strlen('duplicado:')) . ').');
            }
            json_error(500, 'Error interno generando el certificado.');
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        respuesta_ficha($estado, $pCodigo, $RUTA_BASE_URL);
    }
    json_error(409, 'El certificado ya existe.');
}

/* ------------------------------------------------------------------ */
/* Composición: 2 o 3 páginas importadas + campos dibujados + QR       */
/* ------------------------------------------------------------------ */

try {
    $pdf = new setasign\Fpdi\Tcpdf\Fpdi('L', 'pt', array(0, 0, $PAGINA_W, $PAGINA_H), true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->setMargins(0, 0, 0);
    $pdf->setAutoPageBreak(false);
    $pdf->setCellHeightRatio(1);

    $pdf->setSourceFile($RUTA_PLANTILLA);
    $tpl1 = $pdf->importPage(1, '/CropBox');
    $tpl2 = $pdf->importPage(2, '/CropBox');
    $tpl3 = !empty($valores['modulo4']) ? $pdf->importPage(3, '/CropBox') : null;

    $pdf->addPage('L', array($PAGINA_W, $PAGINA_H));
    $pdf->useTemplate($tpl1);

    // La plantilla trae grabada la línea "CURSO ESPECIALIZADO" (AmazingSlab 27,
    // #091172). Si el programa pide otra (el diplomado), se tapa el texto fijo
    // con blanco y se redibuja en la misma posición y color. Se hace antes de
    // los campos para que el nombre del programa quede encima.
    $tipoCurso = isset($silabo['tipo']) ? $silabo['tipo'] : 'CURSO ESPECIALIZADO';
    if ($tipoCurso !== 'CURSO ESPECIALIZADO') {
        $pdf->SetFillColor(255, 255, 255);
        $pdf->rect(378.0, 264.0, 246.0, 30.0, 'F');
        $pdf->SetFont('times', 'B', 27);
        $pdf->SetTextColor(9, 17, 114);
        $pdf->SetXY(378.0, 262.0);
        $pdf->Cell(246.0, 32.0, $tipoCurso, 0, 0, 'C');
    }

    foreach ($CAMPOS as $nombreCampo => $def) {
        if ($def['pag'] !== 1 || !isset($valores[$nombreCampo])) { continue; }
        dibuja_campo($pdf, $def, $valores[$nombreCampo], $PAGINA_H);
    }

    $pdf->addPage('L', array($PAGINA_W, $PAGINA_H));
    $pdf->useTemplate($tpl2);
    foreach ($CAMPOS as $nombreCampo => $def) {
        if ($def['pag'] !== 2 || !isset($valores[$nombreCampo])) { continue; }
        dibuja_campo($pdf, $def, $valores[$nombreCampo], $PAGINA_H);
    }

    // Página 3: continuación del sílabo (módulos IV–VI), sin QR ni panel.
    if ($tpl3 !== null) {
        $pdf->addPage('L', array($PAGINA_W, $PAGINA_H));
        $pdf->useTemplate($tpl3);
        foreach ($CAMPOS as $nombreCampo => $def) {
            if ($def['pag'] !== 3 || !isset($valores[$nombreCampo])) { continue; }
            dibuja_campo($pdf, $def, $valores[$nombreCampo], $PAGINA_H);
        }
    }

    // El QR vive siempre en la página 2, aunque el sílabo continúe en la 3.
    $pdf->setPage(2);

    // Tapa blanca sobre toda la huella del QR de ejemplo (design.md, decisión 4)
    $pdf->SetFillColor(255, 255, 255);
    $pdf->Rect($QR_TAPA['x'], $QR_TAPA['y'], $QR_TAPA['w'], $QR_TAPA['h'], 'F', array(), array(255, 255, 255));

    // QR real del alumno → página de verificación
    $qrUrl = $RUTA_BASE_URL . '/verifica-tu-certificado.html?codigo=' . $pCodigo;
    $pdf->write2DBarcode(
        $qrUrl, 'QRCODE,H',
        $QR_RECT['x'], $QR_RECT['y'], $QR_RECT['w'], $QR_RECT['h'],
        array('border' => false, 'padding' => 0, 'fgcolor' => array(0, 0, 0), 'bgcolor' => array(255, 255, 255)),
        'N'
    );
} catch (Throwable $e) {
    error_log('[certificados] Composicion fallo: ' . $e->getMessage() . ' (codigo ' . $pCodigo . ')');
    json_error(500, 'Error interno generando el certificado.');
}

/* ------------------------------------------------------------------ */
/* Publicar certificados/<codigo>.pdf y redirigir                      */
/* ------------------------------------------------------------------ */

// Escritura atómica: TCPDF escribe a un temporal y el rename publica el PDF
// entero. Antes se escribía directo al destino, así que dos peticiones con el
// mismo código podían dejar un archivo a medias.
$tmp = $salida . '.tmp' . getmypid();
try {
    $pdf->Output($tmp, 'F');
    if (!is_file($tmp) || filesize($tmp) <= 0 || !rename($tmp, $salida)) {
        @unlink($tmp);
        throw new RuntimeException('no se pudo publicar el PDF');
    }
} catch (Throwable $e) {
    @unlink($tmp);
    error_log('[certificados] Escritura del PDF fallo: ' . $e->getMessage() . ' (codigo ' . $pCodigo . ')');
    json_error(500, 'Error interno generando el certificado.');
}

flock($lock, LOCK_UN);
fclose($lock);

if (!is_file($salida)) {
    error_log('[certificados] No se escribio el PDF final (codigo ' . $pCodigo . ')');
    json_error(500, 'Error interno generando el certificado.');
}

if ($claveOk) {
    // Alta de la ficha DESPUÉS de publicar el PDF: si falla, la petición
    // devuelve 500 y el reintento entra por la rama "el PDF ya existe", que
    // solo agrega la ficha. Nunca queda un PDF huérfano ni una ficha sin PDF.
    try {
        $estado = fichas_agregar($rutaFichas, ficha_nueva($fichaDatos));
    } catch (Throwable $e) {
        $motivo = $e->getMessage();
        error_log('[certificados] No se pudo registrar la ficha (' . $pCodigo . '): ' . $motivo);
        if (strpos($motivo, 'duplicado:') === 0) {
            json_error(409, 'Ya existe un certificado de esta persona para este programa (codigo '
                . substr($motivo, strlen('duplicado:')) . ').');
        }
        json_error(500, 'Error interno generando el certificado.');
    }
    respuesta_ficha($estado, $pCodigo, $RUTA_BASE_URL);
}

header('Location: ' . $RUTA_BASE_URL . '/certificados/' . $pCodigo . '.pdf');
exit;
