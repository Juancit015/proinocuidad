# Emisión individual de certificados (sin curso ni matrícula)

Camino para emitir **un certificado suelto** a partir de una tabla (Excel, CSV)
sin dar de alta al alumno en el aula y sin matricularlo en ningún curso.

Existe porque hasta el 2026-12-02 la única emisión automática era la del plugin
`local_certificados`, que dispara con `course_completed`: un agente con una
tabla de nombres no tenía forma de emitir. El endpoint público tampoco
alcanzaba, por dos motivos medidos:

1. Responde **422** si el nombre del programa no coincide con ningún `coincide`
   de `$PROGRAMAS` en `generar-certificado.php` (le pasó al agente del cliente:
   el programa del Excel no estaba configurado).
2. Aunque el PDF se generase, **la ficha de verificación no se creaba**: solo la
   escribe el plugin desde el server. Un PDF sin ficha aparece en
   `/verifica-tu-certificado.html` como «no encontrado».

## Qué cambió en el endpoint

`generar-certificado.php` acepta ahora un modo privilegiado. **Sin clave, el
endpoint responde exactamente como antes** (mismos 400/409/422/302, sin
registrar nada).

| Parámetro | Efecto con clave válida |
|---|---|
| `clave` o cabecera `X-Clave` | Activa el modo. Sin ella (o incorrecta) → 403. |
| `modulo1..6`, `contenido1..6` | Sílabo del reverso en la propia petición. Ya no hace falta que el programa esté en `$PROGRAMAS`. |
| `tipo` | `CURSO ESPECIALIZADO` (por defecto) o `DIPLOMADO ESPECIALIZADO`. |
| `codigo` | Opcional. Si falta, se calcula el correlativo bajo el lock. |
| `sufijo` | Serie del curso (`CAIH`, `CPHIS`, `BPMISO`…). Si falta y el programa ya tiene fichas, se hereda de la última. |
| `dni` | Se guarda en la ficha para poder buscar por DNI. **No se imprime** en el PDF. |

Con clave, la respuesta es **JSON 200** en vez del redirect:

```json
{"success":true,"codigo":"105-2026-12-AEC-CAIH",
 "pdf":"https://proinocuidad.com/certificados/105-2026-12-AEC-CAIH.pdf",
 "ficha":"agregada",
 "verificacion":"https://proinocuidad.com/verifica-tu-certificado.html?codigo=105-2026-12-AEC-CAIH"}
```

`ficha` vale `agregada` o `existente` (reintento idempotente).

## La clave

- Vive en **`/home/guanbhctsy/datos-formularios/credenciales-certificados.php`**,
  fuera del docroot, `chmod 640`, con `<?php return 'la-clave';`.
- Si el archivo **no existe**, el modo privilegiado queda apagado: el endpoint
  ignora `modulo1..6` y no escribe fichas.
- No va al repo, ni al JS, ni a `AGENTS.md`. Se rota editando ese archivo.
- Se envía preferentemente en la cabecera `X-Clave`: la query string de una URL
  acaba en los logs del servidor.

## Receta (una fila del Excel)

```bash
curl -sS -H "X-Clave: $CLAVE" -G https://proinocuidad.com/generar-certificado.php \
  --data-urlencode "nombre=Ana Elena Castro Huamán" \
  --data-urlencode 'programa=CURSO "FORMACIÓN DE AUDITOR INTERNO DEL SISTEMA HACCP"' \
  --data-urlencode "fecha=2026-12-01" \
  --data-urlencode "horas=40" \
  --data-urlencode "dni=45678912" \
  --data-urlencode "sufijo=CAIH" \
  --data-urlencode "modulo1=Módulo I:
Fundamentos del HACCP" \
  --data-urlencode "contenido1=• Los 7 principios
• PPR y HACCP" \
  --data-urlencode "modulo2=Módulo II:
Auditoría" \
  --data-urlencode "contenido2=• Plan de auditoría
• Hallazgos"
```

Reglas del sílabo: los módulos van **sin huecos** (modulo1, modulo2, …), cada
uno con su `contenidoN`, y máximo 6. A partir de `modulo4` la plantilla usa la
tercera página.

Atajo: si el nombre del programa ya está en `$PROGRAMAS` (los que emite el
aula), **no envíes módulos**: el endpoint usa el sílabo aprobado en
`docs/silabos-certificado.md`. Basta `nombre`, `programa`, `fecha`, `horas`,
`dni` y `sufijo`.

## Reglas de duplicado

- Una ficha por persona y programa. Una segunda emisión con otro código
  responde **409** con el código ya existente. Se compara el nombre
  normalizado (sin tildes, minúsculas, espacios colapsados) y el programa; si
  el programa está redactado distinto, manda el sufijo del código.
- Si el PDF ya existe pero la ficha no (murió entre la generación y el alta),
  el reintento **no regenera**: solo agrega la ficha y responde 200.

## Código del certificado

`NNN-AAAA-MM-INI-SUFIJO`, con el mismo correlativo global que el plugin
(máximo de fichas + PDFs en disco, más uno). `INI` = inicial del nombre + las
de los dos últimos apellidos, sin partículas (`de`, `la`, `y`…).

## Después de emitir

1. El PDF queda en `/certificados/<codigo>.pdf`.
2. La ficha entra en `assets/data/certificados.json` con bloqueo y `rename`
   atómico (deja `.bak`; `.bak` y `.lock` responden 404 por `.htaccess`).
3. Comprobar en `https://proinocuidad.com/verifica-tu-certificado.html` por
   código, por DNI y por nombre.

## Lo que no hace

- No matricula ni crea usuarios en el aula.
- No toca la cola del plugin (`local_certificados_cola`); los dos caminos son
  independientes.

## Cuidado con el deploy

`tools/publicar.sh` copia el `assets/` del repo al servidor: **un deploy
sobrescribe `assets/data/certificados.json`** con la copia versionada. Las
fichas emitidas en el server (con clave o por el plugin del aula) desaparecen de
la verificación, aunque su PDF siga en `/certificados/`. Antes de publicar:

```bash
md5sum assets/data/certificados.json                      # repo
# server: md5sum ~/proinocuidad.com/assets/data/certificados.json
```

Si difieren, bajar el del server y commitearlo antes de publicar.
