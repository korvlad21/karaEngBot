<?php

namespace App;

use Illuminate\Support\Facades\DB;

class Quiz
{
    private const CYCLE = 100;
    private const OPTIONS = 12;

    public function handle(int $update, array $message): array
    {
        $chat = $message['chat']['id'];
        $name = $message['from']['username'] ?? $message['from']['first_name'] ?? 'Игрок';
        $text = $message['text'];

        return DB::transaction(function () use ($chat, $name, $text, $update) {
            Player::firstOrCreate(['chat_id' => $chat], ['username' => $name]);
            $player = Player::lockForUpdate()->findOrFail($chat);
            $command = explode('@', explode(' ', $text)[0])[0];

            if ($player->question && ($player->last_update === $update || in_array($command, ['/repeat', '/start'], true))) {
                return [$player->last_message, $player->question['keyboard']];
            }

            if ($player->question && !DB::table('words')->where('id', $player->question['word_id'])->exists()) {
                $player->question = null;
            }
            $intro = $player->question
                ? $this->answer($player, $text)
                : '🎉 Добро пожаловать! Выберите перевод слова.';

            $question = $this->nextQuestion($chat);
            if (!$question) {
                return ['Словарь пока пуст. Попробуйте позже.', []];
            }
            $player->question = $question;
            $player->last_message = $intro."\n❓ Вопрос: ".$question['prompt'];
            $player->last_update = $update;
            $player->save();

            return [$player->last_message, $question['keyboard']];
        }, 3);
    }

    private function nextQuestion(int $chat): ?array
    {
        $words = DB::table('words as w')
            ->leftJoin('word_stats as s', function ($join) use ($chat) {
                $join->on('s.word_id', '=', 'w.id')->where('s.chat_id', $chat);
            })
            ->select('w.*')
            ->orderByRaw('RAND() * (COALESCE(s.los, 0) + 1) / (COALESCE(s.win, 0) + 1) DESC')
            ->limit(self::OPTIONS)
            ->get();

        if ($words->isEmpty()) {
            return null;
        }
        $word = $words->random();
        $english = $word->eng.($word->tran === '' ? '' : " ($word->tran)");
        $askEnglish = (bool) random_int(0, 1);
        $column = $askEnglish ? 'rus' : 'eng';

        return [
            'word_id' => $word->id,
            'type' => $askEnglish ? 'eng' : 'rus',
            'prompt' => $askEnglish ? $english : $word->rus,
            'answer' => $word->$column,
            'display' => $askEnglish ? $word->rus : $english,
            'pair' => "$word->eng — $word->rus",
            'keyboard' => array_chunk($words->pluck($column)->all(), 3),
        ];
    }

    private function answer(Player $player, string $text): string
    {
        $question = $player->question;
        $correct = $text === $question['answer'];
        $key = ['chat_id' => $player->chat_id, 'word_id' => $question['word_id']];
        $stats = DB::table('word_stats')->where($key);
        if (!$stats->exists()) {
            DB::table('word_stats')->insert($key);
        }

        $player->total_count++;
        $mistakes = $player->mistakes ?? [];
        $reply = "💡 Ответ: ".$question['display']."\n";
        if ($correct) {
            $stats->increment('win');
            $player->total_true++;
            $player->cycle_true++;
            $reply .= '✅ Правильно!';
        } else {
            $stats->increment('los', 1, [
                'last_wrong_answer' => $text,
                'correct_answer' => $question['answer'],
                'question_type' => $question['type'],
                'last_error_at' => now(),
            ]);
            $mistakes[] = $question['pair'];
            $reply .= '❌ Неправильно!';
        }

        $count = ($player->total_count - 1) % self::CYCLE + 1;
        $reply .= sprintf("\n📊 Сет(%d): %.2f%%", $count, 100 * $player->cycle_true / $count);
        $reply .= sprintf("\n📈 Всего(%d): %.2f%%", $player->total_count, 100 * $player->total_true / $player->total_count);
        if ($count === self::CYCLE) {
            $player->cycle_true = 0;
            $player->mistakes = [];
            $player->save();
            $reply .= "\n\n🏆 Цикл завершён! Рейтинг:\n".$this->leaderboard($player);
            if ($mistakes) {
                $reply .= "\n📝 Слова с ошибками:\n".implode("\n", $mistakes);
            }
        } else {
            $player->mistakes = $mistakes;
        }

        return $reply;
    }

    private function leaderboard(Player $player): string
    {
        $ranking = DB::table('players')
            ->select('chat_id', 'username')
            ->selectRaw('COALESCE(100.0 * total_true / NULLIF(total_count, 0), 0) AS rate')
            ->orderByDesc('rate')->orderBy('chat_id')->cursor();

        $lines = [];
        $found = false;
        foreach ($ranking as $index => $row) {
            $self = $player->chat_id === $row->chat_id;
            $found = $found || $self;
            if ($index < 5 || $self) {
                $icon = $self ? '📍' : (['🥇', '🥈', '🥉'][$index] ?? '🏅');
                $lines[] = sprintf('%s %d. %s — %.2f%%', $icon, $index + 1, $row->username, $row->rate);
            }
            if ($found && $index >= 4) {
                break;
            }
        }
        return implode("\n", $lines);
    }
}
