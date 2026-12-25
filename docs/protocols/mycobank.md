# Proveedor MycoBank

TaxaImporter puede mantener una copia local de la exportación pública de MycoBank
en PostgreSQL y usarla como fuente remota de un pipeline.

## Requisitos

- PHP 8.2 con extensión `pdo_pgsql` y Docker (`docker`/`psql` en el contenedor)
- Acceso de escritura a la base de datos configurada en
  `config/datasources/mycobank_database.yml`
- Un **CSV ya convertido** a partir de `MBList.xlsx` (no se lee el XLSX
  directamente)

## Preparar el CSV

En **Taxa Runner Admin**, «Refresh MycoBank» sin subir fichero ejecuta
`src/MycoBankDownload.php` (descarga el ZIP oficial a un directorio temporal,
convierte la primera hoja del XLSX a CSV e importa). El árbol `data/downloaded`
del motor puede ir montado solo lectura en el runner.

### Manual

1. Descarga [MBList.zip](https://www.mycobank.org/Images/MBList.zip) y extrae
   `MBList.xlsx`.
2. Ábrelo en LibreOffice Calc o Excel y expórtalo a CSV UTF-8.
3. Coloca el resultado en:

```text
data/downloaded/MycoBank/MBList.csv
```

Con LibreOffice en modo por lotes:

```bash
soffice --headless --convert-to csv --outdir data/downloaded/MycoBank MBList.xlsx
```

El CSV debe conservar las cabeceras originales de MycoBank. Separadores
admitidos: `,`, `;` o tabulación (LibreOffice suele usar `;`).

## Actualizar la tabla

```bash
php src/MycoBankImport.php
```

O indicando la ruta del CSV:

```bash
php src/MycoBankImport.php ./data/downloaded/MycoBank/MBList.csv
```

El importador lanza `COPY ... FROM STDIN WITH (FORMAT csv, HEADER true)` a
través de `docker exec` + `psql`, sin generar un TSV intermedio. Después
valida, sustituye `mycobank_species` en una transacción, crea índices y ejecuta
`ANALYZE`.

## Pipelines Observation.org ↔ MycoBank

Antes, importa los grupos Observation.org:

```bash
php src/ObsImportGroup.php 11   # Setas
php src/ObsImportGroup.php 12   # Musgos y Líquenes
```

| Pipeline | Dirección | Uso |
|----------|-----------|-----|
| `ObsSetas-MycoBank` | Obs setas → MycoBank | ¿Cada taxón de Observation está en MycoBank? |
| `ObsMusgos-MycoBank` | Obs musgos/líquenes → MycoBank | Igual para el grupo 12 |
| `MycoBank-ObsDB` | MycoBank → Obs (grupos 11+12) | ¿Cada nombre MycoBank aparece en Observation? |

```bash
php src/Importer.php clean-species -p ObsSetas-MycoBank
php src/Importer.php clean-species -p ObsMusgos-MycoBank
php src/Importer.php clean-species -p MycoBank-ObsDB
```

Salidas en `data/output/` (`*_ok.csv` / `*_errors.csv`).

`MycoBank-ObsDB` recorre toda la tabla MycoBank (~545k filas); conviene usarlo
con `-s` para reanudar, o priorizar primero los pipelines Obs→MycoBank.

## Usar MycoBank como procesador remoto

```yaml
remote:
  processor: MycoBank\MycoBankSpeciesProcessor
  options:
    datasource: mycobank_database
```

El processor busca el nombre exacto y, si es sinónimo, resuelve el vigente con
`current_mycobank_number`.

Para placeholders de Observation (`Genus spec.` / `Taxon indet.`) comprueba el
taxón superior en MycoBank y, si existe, asigna su `mycobank_number` (y nombre
vigente), no el texto del placeholder.

`name_status` expresa el estado nomenclatural (por ejemplo, `Legitimate`); no
indica por sí solo que el nombre esté aceptado.
