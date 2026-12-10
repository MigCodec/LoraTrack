# ADR 0004 — Posicionamiento BLE con dos referencias

## Contexto

Los activos podían perder su posición cuando quedaban visibles para solo dos referencias. Los escaneos compartidos de una MAC sin activo vinculado tampoco aparecían en el plano.

## Decisión

- Calcular una estimación de baja confianza cuando dos referencias con coordenadas distintas aportan observaciones en el mismo plano. La referencia temporal para scanners es la hora de cada detección BLE.
- Favorecer una intersección de las distancias RSSI que quede dentro del plano. Si quedan dos, usar una posición anterior reciente y con mejor evidencia o representar ambas mediante un punto intermedio y su incertidumbre. Si las distancias son incompatibles, estimar sobre el segmento de las referencias.
- Usar tres o más referencias no colineales para multilateración. Ante geometría colineal, estimar mediante el par más separado.
- Mostrar detecciones BLE recientes por MAC a partir de observaciones normalizadas. Las detecciones se consultan en el plano por organización y no crean registros de inventario.

## Alternativas

Mantener el mínimo de tres daba una solución geométrica determinada, pero dejaba huecos frecuentes. Elegir siempre la intersección de un lado del segmento introducía un sesgo sin evidencia. Crear automáticamente dispositivos o activos a partir de cada MAC habría mezclado inventario con detecciones transitorias.

## Consecuencias

Las estimaciones con dos referencias no confirman zona ni velocidad. Los activos vinculados conservan historial de estimaciones y referencias a las observaciones. Las detecciones sin activo posicionado se muestran durante diez minutos por defecto, siempre que los reportes de sus scanners coincidan dentro de quince segundos entre sí.
