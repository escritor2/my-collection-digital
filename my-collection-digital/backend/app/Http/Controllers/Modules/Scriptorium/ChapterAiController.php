<?php

namespace App\Http\Controllers\Modules\Scriptorium;

use App\Http\Controllers\Controller;
use App\Models\ReaderPosition;
use App\Models\SyncedChapter;
use App\Models\UserBook;
use App\Services\Modules\Ai\GroqClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * IA anti-spoiler sobre capítulos (Passo 5).
 * Contexto = só capítulos <= capítulo da posição salva (e, no capítulo atual,
 * só parágrafos até o parágrafo salvo). O cliente NÃO manda texto: quem monta
 * o contexto é o servidor, a partir do banco sincronizado. Assim não dá para
 * pedir spoiler de capítulo não lido nem injetar texto falso.
 */
class ChapterAiController extends Controller
{
    public function __construct(private readonly GroqClient $groq) {}

    public function chat(Request $request, int $userBookId)
    {
        $userBook = UserBook::with('book')->where('id', $userBookId)
            ->where('user_id', Auth::id())->firstOrFail();
        abort_unless($userBook->book?->source === 'scriptorium', 404);

        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'history' => ['nullable', 'array', 'max:10'],
            'history.*.role' => ['required_with:history', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:4000'],
        ]);

        $position = ReaderPosition::where('user_id', Auth::id())
            ->where('user_book_id', $userBook->id)->where('format', 'chapter')->first();
        $readChapter = (int) ($position?->locator['chapter'] ?? 0);
        $readParagraph = (int) ($position?->locator['paragraph'] ?? 0);

        if ($readChapter < 1) {
            return response()->json(['data' => [
                'reply' => 'Abra um capítulo primeiro: respondo só sobre o que você já leu, sem spoiler.',
                'meta' => ['fallback' => true, 'capitulo_lido' => 0],
            ]]);
        }

        $context = $this->buildContext($userBook->book_id, $readChapter, $readParagraph);
        if ($context === '') {
            return response()->json(['data' => [
                'reply' => 'Não encontrei texto lido ainda para responder sem spoiler.',
                'meta' => ['fallback' => true, 'capitulo_lido' => $readChapter],
            ]]);
        }

        $messages = [
            ['role' => 'system', 'content' => "Você é um assistente de leitura com anti-spoiler rígido.\n"
                ."Livro: \"{$userBook->book->title}\" — {$userBook->book->author}. "
                ."O leitor leu até o capítulo {$readChapter}.\n"
                ."- Responda SOMENTE com base no texto fornecido.\n"
                ."- Se a pergunta for sobre algo depois do capítulo {$readChapter}, diga que ainda não foi lido e não entregue spoiler.\n"
                ."- Não invente capítulo, personagem ou fato que não esteja no texto.\n"
                .'- Responda em português (Brasil).'],
            ['role' => 'user', 'content' => "Texto já lido:\n\n{$context}"],
            ...($data['history'] ?? []),
            ['role' => 'user', 'content' => $data['message']],
        ];

        try {
            $result = $this->groq->chat($messages);
        } catch (\Throwable) {
            $result = ['ok' => false];
        }
        $reply = $result['data']['choices'][0]['message']['content'] ?? null;
        if (! ($result['ok'] ?? false) || ! $reply) {
            return response()->json(['data' => [
                'reply' => 'A IA está indisponível agora. Seu progresso e anotações estão salvos.',
                'meta' => ['fallback' => true, 'capitulo_lido' => $readChapter],
            ]]);
        }

        return response()->json(['data' => [
            'reply' => $reply,
            'meta' => ['fallback' => false, 'capitulo_lido' => $readChapter],
        ]]);
    }

    private function buildContext(int $bookId, int $readChapter, int $readParagraph): string
    {
        $maxChapters = max(1, (int) config('scriptorium.ai_max_chapters', 5));
        $maxChars = max(1000, (int) config('scriptorium.ai_max_chars', 24000));

        $chapters = SyncedChapter::where('book_id', $bookId)->available()
            ->where('number', '<=', $readChapter)
            ->orderByDesc('number')->limit($maxChapters)->get()->reverse();

        $parts = [];
        foreach ($chapters as $chapter) {
            $paragraphs = $chapter->paragraphs ?? [];
            if ($chapter->number === $readChapter && $readParagraph > 0) {
                $paragraphs = array_slice($paragraphs, 0, $readParagraph + 1);
            }
            $parts[] = "## Capítulo {$chapter->number}".($chapter->title ? " — {$chapter->title}" : '')
                ."\n".implode("\n\n", $paragraphs);
        }
        $context = implode("\n\n", $parts);

        // Corta pelo começo (mantém o mais recente) sem passar do limite.
        return mb_strlen($context) > $maxChars ? mb_substr($context, -$maxChars) : $context;
    }
}
