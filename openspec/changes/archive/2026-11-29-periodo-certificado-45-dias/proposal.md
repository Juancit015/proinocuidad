# Proposal

## Why

El período de un mes resolvía el caso del diplomado, pero Juan pidió 45 días:
es el plazo que quiere declarar en el certificado y deja el diplomado de 384
horas en 8,5 h por día. Además pidió aplicar el cambio a los certificados ya
emitidos, no solo a los nuevos.

## What Changes

- El default de `fecha_inicio` pasa de un mes a **45 días** antes de `fecha`,
  en el generador y en el plugin de emisión automática.
- Desaparece el recorte de día al último del mes: con un desplazamiento en
  días no hay desborde de mes que corregir.
- Se regeneran los PDF ya emitidos y se ajusta `fecha_inicio` en
  `assets/data/certificados.json` para que la página de verificación y el PDF
  digan lo mismo.

## Capabilities

### Modified Capabilities

- `emision-certificados`: el default de `fecha_inicio` es 45 días antes de
  `fecha`.

## Impact

- `generar-certificado.php` y `classes/emisor.php`: una línea cada uno.
- `certificados/*.pdf`: se rehacen con el mismo código de registro y los
  mismos datos; solo cambia el período impreso.
- `assets/data/certificados.json`: `fecha_inicio` de las fichas locales.
- Las 28 fichas históricas con PDF en Google Drive no se tocan: su período es
  el del curso real y su archivo no lo genera este sistema.
