# Indicadores (ojsIndicadores)

Plugin genérico de indicadores de uso para OJS: estadísticas, clics al PDF remoto, reportes COUNTER R5.1 con SUSHI y formato OAI para OpenAIRE. Se opera por API desde el backoffice.

- **Plataforma:** OJS 3.3
- **Carpeta en OJS:** `plugins/generic/indicadores`
- **Documentación del plan:** `PLUGINS_OJS.md`

## Instalación

1. Copiar la carpeta en `plugins/generic/indicadores` (el nombre de la carpeta debe ser `indicadores`).
2. Ejecutar `php tools/upgrade.php upgrade` o habilitar el plugin en *Ajustes → Sitio web → Plugins*. Las tablas también se crean solas en la primera llamada.
3. Habilitar el plugin **Usage Statistics** de OJS: de él salen las visitas y descargas (tabla `metrics`).
4. Para que los clics al PDF remoto se cuenten, el tema debe enlazar las galeradas remotas a `/indicadores/pdf/{galleyId}` (lo hace ojsTheme).

## Qué cuenta

| Indicador | Fuente |
|---|---|
| Visitas a la página del artículo | `metrics` de OJS (Usage Statistics, sin robots ni dobles clics) |
| Descargas de archivos, por galerada | `metrics` de OJS |
| Clics al PDF remoto | Tabla propia `indicadores_clics`. Se guardan todos, pero solo cuentan los que no son de robot ni se repiten en 30 segundos |

No se guarda la IP: solo un hash de IP + navegador + galerada para detectar dobles clics.

## Endpoints

Cuelgan de `/api/v1/stats/publications/indicadores` (OJS 3.3 solo enruta `stats/publications`, `stats/editorial` y `stats/users`). Requieren rol de gestor de la revista.

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `/articles?desde=AAAA-MM&hasta=AAAA-MM&count=&offset=&searchPhrase=&issueId=` | Artículos publicados con sus totales del periodo. Sin fechas: los últimos 12 meses completos |
| GET | `/articles/{submissionId}?desde=&hasta=` | Un artículo: totales, mes a mes, número y galeradas |
| GET | `/counter/{tr\|ir}?desde=&hasta=&format=json\|tsv` | Reporte COUNTER R5.1: TR (la revista por año de publicación) o IR (artículos) |
| GET / PUT | `/settings` | `openaire` (activa el formato OAI) y `registryRecord` (URL en el COUNTER Registry) |
| GET / POST | `/sushi/clientes` | Bibliotecas con acceso a SUSHI. `POST {name, customerId?}` devuelve la `apiKey` **una sola vez** |
| PUT / DELETE | `/sushi/clientes/{clienteId}` | `{enabled}` para suspender, o borrar |

Totales de un artículo: `views`, `downloads`, `remoteClicks` y `requests` (descargas + clics).

## Páginas públicas

| Ruta | Qué hace |
|---|---|
| `/index.php/<revista>/indicadores/pdf/{galleyId}` | Cuenta el clic y redirige al PDF remoto. Solo galeradas de artículos publicados con URL remota |
| `/index.php/<revista>/sushi/r51/status` | Estado del servicio SUSHI |
| `/index.php/<revista>/sushi/r51/members`, `/reports`, `/reports/tr`, `/reports/ir` | SUSHI R5.1 con `customer_id` y `api_key`. Fechas `begin_date`, `end_date` (AAAA-MM o AAAA-MM-DD). `format=tsv` para el reporte tabular |
| `/index.php/<revista>/oai?verb=ListRecords&metadataPrefix=oai_openaire` | Registros con las Guías de OpenAIRE v4 (una vez activado `openaire`) |

## Reportes COUNTER

- **TR:** la revista (`Data_Type` Journal) con ISSN, una línea de uso por año de publicación (YOP) de sus artículos.
- **IR:** cada artículo (`Data_Type` Article), con la revista como padre.
- Métricas: `Total_Item_Investigations` (visitas + descargas + clics) y `Total_Item_Requests` (descargas + clics).
- No se reportan las métricas `Unique_*`: necesitan datos por sesión que la tabla `metrics` de OJS 3.3 no guarda.
- Los meses y títulos sin uso se omiten, como pide la norma.
- Generar estos reportes no autoriza a usar la marca "COUNTER Compliant": eso requiere la auditoría.

## OpenAIRE

Un registro por artículo, tipo *journal article* (`c_6501`), con ISSN de la
revista (`IsPartOf`), volumen, número y páginas (`oaire:citation*`), financiadores,
licencia (la del artículo o la de la revista) y el PDF.

## Estructura

```
IndicadoresPlugin.inc.php        hooks: API, páginas, OAI
api/v1/                          IndicadoresStatsController, IndicadoresSettingsController
classes/IndicadoresStats         lee metrics y clics por mes
classes/IndicadoresArticles      artículos, número, galeradas e ítems COUNTER
classes/IndicadoresClicDAO       registro de clics (robots, dobles clics)
classes/IndicadoresRobots        detección de robots por navegador (más patrones en classes/robots.txt)
classes/IndicadoresSushiClientDAO bibliotecas con acceso a SUSHI
classes/counter/                 reporte COUNTER R5.1 en JSON y TSV
classes/oai/                     formato oai_openaire
pages/                           clic al PDF y SUSHI
```

### Tablas

| Tabla | Guarda |
|---|---|
| `indicadores_clics` | Clic al PDF remoto: artículo, galerada, fecha, mes, hash de sesión, robot, doble clic |
| `indicadores_sushi_clientes` | Bibliotecas autorizadas para SUSHI y el hash de su llave |

## Notas y límites

- Solo OJS 3.3.x.
- El país del clic queda vacío: OJS 3.3 no expone la geolocalización fuera de Usage Statistics.
- El formato `oai_openaire` valida contra el esquema oficial de OpenAIRE v4. Se declara acceso abierto (`c_abf2`) para todos los artículos.

## Autor y licencia

- **Autor:** David Prudencio
- **Copyright:** © 2026 VLIM
- **Licencia:** GNU General Public License v3 (GPLv3). Texto completo: <https://www.gnu.org/licenses/gpl-3.0.html>.
