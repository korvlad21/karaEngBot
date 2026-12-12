<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('words:import {file?} {--demo}', function () {
    if ($this->option('demo')) {
        if (!app()->environment('local') || DB::table('words')->exists()) {
            return 0;
        }
        $path = database_path('demo.csv');
    } else {
        $path = $this->argument('file');
    }

    if (!$path || !is_file($path) || !is_readable($path)) {
        $this->error('Укажите доступный CSV-файл с заголовком eng,tran,rus.');
        return 1;
    }

    $file = new SplFileObject($path);
    $file->setCsvControl(',', '"', '');
    if (trim(ltrim($file->fgets(), "\xEF\xBB\xBF")) !== 'eng,tran,rus') {
        $this->error('Ожидается заголовок eng,tran,rus.');
        return 1;
    }

    $count = DB::transaction(function () use ($file) {
        $count = 0;
        while (($row = $file->fgetcsv()) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== 3 || !mb_check_encoding($row, 'UTF-8')) {
                throw new RuntimeException('Неверный формат CSV в строке '.($count + 2));
            }
            [$eng, $tran, $rus] = array_map('trim', $row);
            if ($eng === '' || $rus === '' || mb_strlen($eng) > 160 || mb_strlen($rus) > 160 || mb_strlen($tran) > 255) {
                throw new RuntimeException('Проверьте длину полей в строке '.($count + 2));
            }
            DB::table('words')->upsert([compact('eng', 'tran', 'rus')], ['eng', 'rus'], ['tran']);
            $count++;
        }
        return $count;
    });
    $this->info("Обработано слов — $count.");
})->purpose('Импортировать словарь из CSV');
