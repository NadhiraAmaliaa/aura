<?php

namespace App\Console\Commands;

use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportEducationData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'data:import-education
        {--universities=database/data/perguruan-tinggi.csv : Path to the universities CSV}
        {--study-programs=database/data/program-studi.csv : Path to the study programs CSV}
        {--fresh : Remove the existing Perguruan Tinggi institutions, their study programs and study programs without an institution before importing; schools and their majors are kept (refused while any intern exists, archived interns included)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import the universities and study programs master data from the provided CSV datasets.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $universitiesPath = base_path((string) $this->option('universities'));
        $studyProgramsPath = base_path((string) $this->option('study-programs'));

        if (! is_file($universitiesPath)) {
            $this->error("Universities CSV not found: {$universitiesPath}");

            return self::FAILURE;
        }

        if (! is_file($studyProgramsPath)) {
            $this->error("Study programs CSV not found: {$studyProgramsPath}");

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            // Deleting the universities and study programs would clear the
            // university and study program of every intern using them
            // (nullOnDelete), archived interns included, so --fresh only runs
            // on a database without interns. Nothing is deleted or imported.
            $interns = Intern::withTrashed()->count();

            if ($interns > 0) {
                $this->error("Refusing to run with --fresh: {$interns} intern record(s) exist, archived interns included. "
                    .'Removing all universities and study programs would clear their university and study program. '
                    .'Run the import without --fresh to add only the missing records.');

                return self::FAILURE;
            }

            // The datasets only hold higher education. Schools (Sekolah) and
            // their majors are managed by administrators and are kept. The
            // institutions are selected by a subquery, not a list of ids, to
            // stay within SQL Server's parameter limit.
            $this->warn('Removing existing Perguruan Tinggi master data (study programs, institutions); schools and their majors are kept...');
            $higherEducation = University::query()
                ->select('id')
                ->where('institution_type', University::TYPE_PERGURUAN_TINGGI);

            // Order matters: study programs reference universities.
            StudyProgram::query()
                ->whereNull('university_id')
                ->orWhereIn('university_id', $higherEducation)
                ->delete();
            University::query()
                ->where('institution_type', University::TYPE_PERGURUAN_TINGGI)
                ->delete();
        }

        $this->importUniversities($universitiesPath);
        $this->importStudyPrograms($studyProgramsPath);

        $this->info('Education master data imported successfully.');

        return self::SUCCESS;
    }

    /**
     * Import universities from the CSV file.
     *
     * Columns: No, Nama, LLDikti.
     */
    protected function importUniversities(string $path): void
    {
        $this->line('Importing universities...');

        $existing = University::query()
            ->pluck('id', 'name')
            ->all();

        $batch = [];
        $imported = 0;
        $now = now();

        foreach ($this->readCsv($path) as $row) {
            $name = $this->clean($row[1] ?? '');

            if ($name === '' || isset($existing[$name])) {
                continue;
            }

            // Guard against duplicate names within the same file.
            $existing[$name] = true;

            $batch[] = [
                'name' => $name,
                'lldikti' => $this->clean($row[2] ?? '') ?: null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            // 5 columns per row; keep each statement well under SQL Server's
            // 2100-parameter limit.
            if (count($batch) >= $this->maxRowsPerInsert(5)) {
                DB::table('universities')->insert($batch);
                $imported += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('universities')->insert($batch);
            $imported += count($batch);
        }

        $this->info("  Universities imported: {$imported}");
    }

    /**
     * Import study programs from the CSV file, linking each to its university
     * by name when a matching university exists.
     *
     * Only Perguruan Tinggi institutions are matched: a school with the same
     * name as a dataset university never receives the dataset's programs.
     *
     * Columns: No, Nama Prodi, Nama PT, Jenjang, LLDikti.
     */
    protected function importStudyPrograms(string $path): void
    {
        $this->line('Importing study programs...');

        // Map university name => id for linking, loaded once.
        $universityIds = University::query()
            ->where('institution_type', University::TYPE_PERGURUAN_TINGGI)
            ->pluck('id', 'name')
            ->all();

        // Track existing (university_id, name, level) tuples to avoid duplicates.
        // The level is part of the key because a university may offer the same
        // program name at different levels (e.g. D-III and S1).
        $existing = StudyProgram::query()
            ->select(['university_id', 'name', 'level'])
            ->get()
            ->map(fn ($program): string => $this->pairKey($program->university_id, $program->name, $program->level))
            ->flip()
            ->all();

        $batch = [];
        $imported = 0;
        $now = now();

        foreach ($this->readCsv($path) as $row) {
            $name = $this->clean($row[1] ?? '');
            $universityName = $this->clean($row[2] ?? '');

            if ($name === '') {
                continue;
            }

            $universityId = $universityName !== '' ? ($universityIds[$universityName] ?? null) : null;
            $level = $this->clean($row[3] ?? '') ?: null;
            $key = $this->pairKey($universityId, $name, $level);

            if (isset($existing[$key])) {
                continue;
            }

            $existing[$key] = true;

            $batch[] = [
                'university_id' => $universityId,
                'name' => $name,
                'level' => $level,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            // 6 columns per row; keep each statement well under SQL Server's
            // 2100-parameter limit.
            if (count($batch) >= $this->maxRowsPerInsert(6)) {
                DB::table('study_programs')->insert($batch);
                $imported += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('study_programs')->insert($batch);
            $imported += count($batch);
        }

        $this->info("  Study programs imported: {$imported}");
    }

    /**
     * Read a CSV file row by row as a generator to keep memory usage low.
     *
     * The first (header) row is skipped.
     *
     * @return \Generator<int, array<int, string>>
     */
    protected function readCsv(string $path): \Generator
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return;
        }

        try {
            $isHeader = true;

            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if ($isHeader) {
                    $isHeader = false;

                    continue;
                }

                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Normalise a CSV cell: strip a UTF-8 BOM, trim surrounding whitespace and
     * collapse common HTML entities found in the source data.
     */
    protected function clean(string $value): string
    {
        $value = str_replace("\xEF\xBB\xBF", '', $value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($value);
    }

    /**
     * Build a stable key for a (university_id, name, level) tuple.
     */
    protected function pairKey(?int $universityId, string $name, ?string $level = null): string
    {
        return ($universityId ?? 0).'|'.mb_strtolower($name).'|'.mb_strtolower((string) $level);
    }

    /**
     * The maximum number of rows that can be inserted in a single statement
     * for a table with the given number of bound columns per row.
     *
     * SQL Server allows at most 2100 bound parameters per statement, so the
     * batch size must scale down as the column count grows. The result is also
     * capped so that very large multi-row INSERT statements do not exhaust the
     * SQL Server query memory pool on constrained editions.
     */
    protected function maxRowsPerInsert(int $columnsPerRow): int
    {
        $maxParameters = 2000;
        $maxRows = 100;

        $byParameters = (int) floor($maxParameters / max(1, $columnsPerRow));

        return max(1, min($maxRows, $byParameters));
    }
}
