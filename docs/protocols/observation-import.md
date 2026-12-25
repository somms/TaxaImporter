# Importación Observation.org

Los listados de especies de Observation.org se pueden descargar en **CSV** o **SQLite**.
Ambos formatos se cargan en la tabla PostgreSQL `obs_species`.

- **Sin `speciesgroup_id`**: importa **todos** los grupos presentes en el fichero (el id de
  grupo viene por taxón: `species."group"` en SQLite; columna `group` o `speciesgroup_id` en CSV).
- **Con `speciesgroup_id`**: reemplaza solo ese grupo (útil con exports mono-grupo o con un
  export completo del que solo quieres actualizar uno).

## Uso

Desde la raíz del proyecto:

```bash
# Todos los grupos del fichero (export completo CSV/SQLite)
php src/ObsImportGroup.php ./data/downloaded/Observation.org/archivo.sqlite
php src/ObsImportGroup.php ./data/downloaded/Observation.org/archivo.csv

# Solo un grupo
php src/ObsImportGroup.php 11 ./ruta/al/archivo.sqlite
php src/ObsImportGroup.php 2 ./ruta/al/archivo.csv

# Por id de grupo (busca el fichero más reciente en data/downloaded/Observation.org)
php src/ObsImportGroup.php 11   # Setas
php src/ObsImportGroup.php 12   # Musgos y Líquenes
```

En Taxa Runner Admin el mismo contrato: campo de species group id vacío = todos los grupos
del CSV/SQLite subido.

## SQLite

El export de Observation.org incluye, entre otras, las tablas `species`, `family`,
`species_group` y `species_type`. Se importan las filas de `species` (filtradas al grupo
si se indicó id), resolviendo la familia con `family.id = species.rank` y el tipo con
`species_type`. El id de grupo por taxón es `species."group"`.

## CSV

Sigue siendo válido el formato histórico (delimitador `;` o `,`) y el export moderno con
columnas `id`, `scientific name`, `group`, etc. Sin id de grupo en la línea de comando, el
CSV debe traer `group` (numérico o etiqueta conocida) o `speciesgroup_id`.

## Comparación con MycoBank

Tras importar los grupos 11 y 12:

```bash
php src/Importer.php clean-species -p ObsSetas-MycoBank
php src/Importer.php clean-species -p ObsMusgos-MycoBank
```

Los datasources `obs_species_setas_database` y
`obs_species_mosses_lichens_database` filtran `obs_species` por
`speciesgroup_id` sin tablas auxiliares. Detalle en `docs/mycobank.md`.
