# ADR-0054: A lot is imported from the administration, as an Omeka job

## Estado

**Aceptado (2026-12-30)**, by the owner, who chose it that day over asking the systems department to run the
commands. TASK-118. The commands of omeka-s-cli stay.

## Contexto

Steps 8 and 9 of the deployment (integrity report, recomputing the derived values, importing the lots) needed a
console on the server. Whoever does the migration is an administrator of Omeka and has no console, so each lot meant
a request to another department, twice: once for the simulation and once for the import. Recomputing the derived values
already had a button.

## Alternativas consideradas

- **Ask the systems department for each run.** Nothing to build; slow, and the person who reads the report is not the
  one who runs the command.
- **Load the resources over the REST API from outside.** No console either, but the propose transition, the resolution
  of the vocabularies, the checks of the media and the report live in the module: they would have to be written again.
- **A screen that runs the same importer as an Omeka job (chosen).**

## Decisión

1. OER Manager has «Importar lote» and «Integridad». Both run a job with the code of the command (`LotImporter`,
   `IntegrityReportJob::report()`), and their report is the one the command writes.
2. **Uploading a lot only simulates it.** The import is launched from the result of a finished simulation, with the same
   lot and the same options, so nobody imports a file that was not simulated. The simulation of the screen also asks
   for each file (HEAD, without downloading it): the command's `--dry-run` does not.
3. **Only the global administrator** has these screens. An import writes in the name of a curator and decides which
   servers Omeka asks for files. A server is written with its whole name; an IP address and a whole top-level
   domain are refused.
4. **The lot and the report are kept in the arguments of the job**, compressed and encoded (`PackedJson`: base64 of gzip
   of JSON). There is no new table (NFR-002) and no file to look after, and they last as long as the job. They are
   encoded because the job page of Omeka prints the arguments without escaping them, and a lot is text from outside.
   `GET /api/jobs/:id` gives them in `o:args` (`lot`, `result`, `counts`), so a tool can read the result.
5. **One import writes at a time**, from the screen or the console, with a lock of the database
   (`GET_LOCK`). Without the lock nothing is imported. SQLite, which is only for development, has no such lock and
   relies on the check of the screen, which does not see the console: there, run one import at a time.
6. An import can be stopped between two resources. Running it again goes on, because what is already imported is
   skipped.

## Consecuencias

- The migration needs no console, except `oer:migrate-axes`, which still has no screen.
- Omeka must be able to start background jobs, and the server must reach the servers of the files.
- A process that is killed in the middle of a resource can leave a private item half made, and a new run skips it. The
  command has the same limit. The screen says so when a job ends without a result.
- A server name that resolves to a private address is accepted: the servers of the Administration may do so from
  inside its network. The protection is that only the global administrator writes the names.
- The size of a lot is limited to 5 MB, and to what PHP accepts in an upload.
- Whoever deletes the jobs of Omeka deletes these reports. The resources are not touched.

## Fuentes

- `docs/deployment.md`, steps 8 and 9; NFR-002; the lot format
  (`docs/superpowers/specs/2026-12-18-task-072-lote-json-format-design.md`).
- Request of the owner (2026-12-30).
