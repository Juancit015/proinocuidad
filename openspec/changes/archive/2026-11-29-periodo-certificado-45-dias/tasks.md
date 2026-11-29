# Tasks

## 1. Código

- [x] 1.1 `generar-certificado.php`: default de `$tsIni` a `strtotime('-45 days')`
      y fuera la función `un_mes_antes()`.
- [x] 1.2 `classes/emisor.php`: default de `$fechaIni` a 45 días y fuera el
      método `unMesAntes()`.
- [x] 1.3 Corregir el mes «Setiembre» a minúscula: salía «del 25 de Setiembre
      al 9 de noviembre» en medio de la frase.

## 2. Certificados ya emitidos

- [x] 2.1 Backup de los 91 PDF y del JSON en
      `~/backups/pre-45dias-2026-11-29/` (65 MB, tar + md5).
- [x] 2.2 Regenerar las 83 fichas locales: 83/83 correctas, 0 fallos. Cada PDF
      se apartó antes de pedirlo, para que el 409 del endpoint no bloqueara.
- [x] 2.3 Regenerar los 4 PDF reales sin ficha (101 a 104), con los datos
      leídos del propio PDF.
- [x] 2.4 Ajustar `fecha_inicio` en `assets/data/certificados.json`: 83 fichas
      a 45 días. Las 28 históricas con PDF en Drive no se tocan.

## 3. Verificación

- [x] 3.1 Los 91 PDF abren: cabecera `%PDF-`, `%%EOF` y tamaño mínimo.
- [x] 3.2 Muestras por texto: BPMISO, CLSAN, CPHIS, CHFSSC, CAIH, CIABPPH y el
      diplomado, todas «del 25 de setiembre al 9 de noviembre» (45 días).
- [x] 3.3 Página de verificación: el código 016-2026-11-AJJ-BPMISO muestra
      25/09/2026 a 09/11/2026 y el PDF descarga con 200; la búsqueda por DNI
      sigue encontrando el 098.
- [x] 3.4 `php -l` y md5 repo = server en el endpoint y en el plugin.

## Notas

- `generar-certificado.php` no está en la lista blanca de `publicar.sh`; se
  parchea por `fs_edit` y se compara el md5 a mano.
- Los PDF 099 y 100 (demo) y los de prueba `CODIGO-001` y `SGCIA-26-001`
  conservan el período viejo: no son fichas y están pendientes de borrar.
