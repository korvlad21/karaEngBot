<?php

namespace App;

use Illuminate\Support\Facades\DB;

class Reports
{
    public function handle(array $message): ?string
    {
        $args = preg_split('/\s+/', trim($message['text']));
        $command = strtolower(explode('@', $args[0])[0]);
        $commands = ['/stats', '/wrong_words', '/problem_words', '/user_errors', '/help_admin',
            '/export_errors', '/clear_errors', '/word_analysis'];

        if (!in_array($command, $commands, true)) {
            return null;
        }
        if (!in_array((string) $message['from']['id'], config('telegram.admins'), true)
            || $message['chat']['type'] !== 'private') {
            return 'Отчёты доступны администратору в личном чате.';
        }

        $errors = DB::table('word_stats')->where('los', '>', 0);
        if ($command === '/stats') {
            $stats = $errors->selectRaw('SUM(los) AS total, COUNT(DISTINCT chat_id) AS players,
                COUNT(DISTINCT word_id) AS words, AVG(los) AS attempts')->first();
            return sprintf("📊 Ошибок — %d\nПользователей — %d\nСлов — %d\nВ среднем ошибок на слово у игрока — %.2f",
                $stats->total, $stats->players, $stats->words, $stats->attempts);
        }

        if ($command === '/help_admin') {
            return "/stats — сводка ошибок\n/wrong_words [лимит] — топ слов\n/problem_words [лимит] — список проблемных слов\n/user_errors ID [лимит] — ошибки игрока\n/help_admin — справка";
        }

        if ($command === '/user_errors') {
            if (!preg_match('/^-?\d+$/', $args[1] ?? '')) {
                return 'Используйте /user_errors ID [лимит]';
            }
            $rows = $errors->where('chat_id', $args[1])->orderByDesc('last_error_at')
                ->limit($this->limit($args[2] ?? '', 20, 100))->get();
            $lines = $rows->map(fn ($row) =>
                "$row->correct_answer — $row->last_wrong_answer\nТип вопроса — $row->question_type, ошибок — $row->los, $row->last_error_at UTC"
            );
        } elseif (in_array($command, ['/wrong_words', '/problem_words'], true)) {
            $top = $command === '/wrong_words';
            $rows = $errors->join('words', 'words.id', '=', 'word_stats.word_id')
                ->selectRaw('eng, rus, SUM(los) AS total, COUNT(*) AS players')
                ->groupBy('word_id', 'eng', 'rus')->orderByDesc('total')->orderBy('word_id')
                ->limit($this->limit($args[1] ?? '', $top ? 10 : 20, $top ? 50 : 100))->get();
            $lines = $rows->map(fn ($row) =>
                "$row->eng — $row->rus\nОшибок — $row->total, пользователей — $row->players"
            );
        } else {
            return 'Эта команда в разработке.';
        }

        return $lines->isEmpty() ? 'Ошибок пока нет.' : $lines->implode("\n\n");
    }

    private function limit(string $input, int $default, int $max): int
    {
        return ctype_digit($input) && $input > 0 && $input <= $max ? (int) $input : $default;
    }
}
