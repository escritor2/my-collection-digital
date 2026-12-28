<?php

namespace App\Services\Modules\Scriptorium;

use App\Models\Book;
use App\Models\ReadingNotification;
use App\Models\SyncedChapter;
use App\Models\UserBook;
use Illuminate\Support\Facades\DB;

/**
 * Sincronização idempotente Scriptorium -> Meu Acervo (Passo 2).
 * Rodar duas vezes não duplica: chave é scriptorium_book_id/chapter_id e
 * capítulo igual (mesmo content_hash) é ignorado.
 * Despublicação marca removed_at; NUNCA apaga capítulo, posição ou anotação.
 */
class ScriptoriumSyncService
{
    public function __construct(private readonly ScriptoriumClient $client) {}

    /**
     * @param  bool  $full  true = lista completa (detecta remoção por ausência);
     *                      false = só novidades desde o último sync ok.
     * @return array relatório com contadores
     */
    public function sync(bool $full = false): array
    {
        $report = ['livros_criados' => 0, 'livros_atualizados' => 0, 'livros_removidos' => 0,
            'capitulos_criados' => 0, 'capitulos_atualizados' => 0, 'capitulos_iguais' => 0,
            'capitulos_removidos' => 0, 'avisos' => 0];
        $startedAt = now();

        try {
            if ($full) {
                $livros = $this->client->livros();
                $seenBookIds = [];
                foreach ($livros as $payload) {
                    $seenBookIds[] = (string) $this->field($payload, ['id', 'livro_id']);
                    $this->syncBook($payload, $report, reconcileChapters: true);
                }
                $this->markMissingBooksRemoved($seenBookIds, $report);
            } else {
                $desde = DB::table('scriptorium_sync_state')->value('last_synced_at');
                $nov = $this->client->novidades($desde ? \Illuminate\Support\Carbon::parse($desde)->toIso8601String() : null);
                foreach ($nov['livros'] as $payload) {
                    // Novidades pode trazer só o resumo: busca o detalhe p/ capítulos.
                    $id = (string) $this->field($payload, ['id', 'livro_id']);
                    $detalhe = isset($payload['capitulos']) ? $payload : $this->client->livro($id);
                    $this->syncBook($detalhe, $report, reconcileChapters: true);
                }
                foreach ($nov['removidos'] as $rem) {
                    $this->applyTombstone(is_array($rem) ? $rem : ['livro_id' => $rem], $report);
                }
            }

            DB::table('scriptorium_sync_state')->updateOrInsert(['id' => 1], [
                'last_synced_at' => $startedAt, 'last_status' => 'ok',
                'last_error' => null, 'last_report' => json_encode($report),
                'updated_at' => now(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            DB::table('scriptorium_sync_state')->updateOrInsert(['id' => 1], [
                'last_status' => 'erro', 'last_error' => $e->getMessage(),
                'last_report' => json_encode($report),
                'updated_at' => now(), 'created_at' => now(),
            ]);
            throw $e;
        }

        return $report;
    }

    private function field(array $a, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                return $a[$k];
            }
        }

        return $default;
    }

    private function syncBook(array $payload, array &$report, bool $reconcileChapters): void
    {
        $scriptoriumId = (string) $this->field($payload, ['id', 'livro_id']);
        if ($scriptoriumId === '') {
            return;
        }
        // Detalhe pode vir aninhado: {livro:{...}, capitulos:[...]}
        $capitulos = $payload['capitulos'] ?? $payload['chapters'] ?? null;
        $livro = $payload['livro'] ?? $payload;
        $autor = $livro['autor'] ?? $livro['author'] ?? null;

        $book = Book::firstOrNew(['scriptorium_book_id' => $scriptoriumId]);
        $isNew = ! $book->exists;
        $book->fill([
            'source' => 'scriptorium',
            'title' => $this->field($livro, ['titulo', 'title'], 'Sem título'),
            'author' => is_array($autor) ? ($autor['nome'] ?? $autor['name'] ?? 'Autor desconhecido') : ($autor ?? 'Autor desconhecido'),
            'scriptorium_author_id' => is_array($autor) ? (string) ($autor['id'] ?? '') ?: null : null,
            'description' => $this->field($livro, ['sinopse', 'descricao', 'description']),
            'cover_url' => $this->field($livro, ['capa', 'capa_url', 'cover_url', 'cover']),
            'categories' => array_values(array_filter([
                $this->field($livro, ['genero', 'genre']),
                ...((array) ($livro['tags'] ?? [])),
            ])),
            'chapters_count' => (int) $this->field($livro, ['capitulos_count', 'total_capitulos', 'chapters_count'], is_array($capitulos) ? count($capitulos) : 0),
            'scriptorium_updated_at' => $this->field($livro, ['atualizado_em', 'updated_at']),
            'removed_at' => null, // voltou a ser publicado
        ]);
        $book->save();
        $report[$isNew ? 'livros_criados' : 'livros_atualizados']++;

        if (! is_array($capitulos)) {
            // Resumo sem capítulos: busca detalhe uma vez.
            $detalhe = $this->client->livro($scriptoriumId);
            $capitulos = $detalhe['capitulos'] ?? $detalhe['chapters'] ?? [];
        }

        $seenChapterIds = [];
        foreach ($capitulos as $cap) {
            $numero = (int) $this->field($cap, ['numero', 'number'], 0);
            if ($numero < 1) {
                continue;
            }
            // Só publicado e liberado entra (a API já filtra; defesa em profundidade).
            $status = strtolower((string) $this->field($cap, ['status'], 'publicado'));
            if (in_array($status, ['rascunho', 'draft', 'agendado', 'scheduled'], true)) {
                continue;
            }
            $seenChapterIds[] = $this->syncChapter($book, $scriptoriumId, $cap, $numero, $report);
        }

        if ($reconcileChapters) {
            // Capítulo que sumiu da lista publicada = despublicado.
            // Marca removido; anotações/posições (reader_*) não são tocadas.
            $removed = SyncedChapter::where('book_id', $book->id)
                ->whereNull('removed_at')
                ->whereNotIn('scriptorium_chapter_id', array_filter($seenChapterIds))
                ->update(['removed_at' => now()]);
            $report['capitulos_removidos'] += $removed;
            $book->update(['chapters_count' => SyncedChapter::where('book_id', $book->id)->whereNull('removed_at')->count()]);
        }
    }

    private function syncChapter(Book $book, string $scriptoriumBookId, array $cap, int $numero, array &$report): string
    {
        $chapterId = (string) $this->field($cap, ['id', 'capitulo_id'], $scriptoriumBookId.':'.$numero);

        // Texto pode vir no detalhe ou só na rota do capítulo.
        $paragraphs = $cap['paragrafos'] ?? $cap['paragraphs'] ?? null;
        $content = $this->field($cap, ['conteudo', 'texto', 'content']);
        if ($paragraphs === null && $content === null) {
            $full = $this->client->capitulo($scriptoriumBookId, $numero);
            $cap = array_merge($cap, $full);
            $chapterId = (string) $this->field($cap, ['id', 'capitulo_id'], $chapterId);
            $paragraphs = $cap['paragrafos'] ?? $cap['paragraphs'] ?? null;
            $content = $this->field($cap, ['conteudo', 'texto', 'content']);
        }
        if ($paragraphs === null && is_string($content)) {
            $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', strip_tags($content)))));
        }
        if ($content === null && is_array($paragraphs)) {
            $content = implode("\n\n", $paragraphs);
        }
        $hash = hash('sha256', (string) $content);

        $existing = SyncedChapter::where('scriptorium_chapter_id', $chapterId)->first();
        if ($existing && $existing->content_hash === $hash && $existing->removed_at === null
            && $existing->number === $numero) {
            $report['capitulos_iguais']++;

            return $chapterId;
        }

        $isNew = ! $existing;
        // Renumeração/troca de id: libera o (book_id, number) sem apagar a
        // linha antiga (anotações apontam p/ locator, não p/ esta linha).
        SyncedChapter::where('book_id', $book->id)->where('number', $numero)
            ->where('scriptorium_chapter_id', '!=', $chapterId)
            ->get()->each(fn (SyncedChapter $old) => $old->update([
                'number' => 1_000_000 + $old->id, 'removed_at' => $old->removed_at ?? now(),
            ]));
        SyncedChapter::updateOrCreate(
            ['scriptorium_chapter_id' => $chapterId],
            [
                'book_id' => $book->id,
                'scriptorium_book_id' => $scriptoriumBookId,
                'number' => $numero,
                'title' => $this->field($cap, ['titulo', 'title']),
                'content' => $content,
                'paragraphs' => $paragraphs,
                'word_count' => $paragraphs ? str_word_count(implode(' ', $paragraphs)) : 0,
                'content_hash' => $hash,
                'published_at' => $this->field($cap, ['publicado_em', 'published_at']),
                'scriptorium_updated_at' => $this->field($cap, ['atualizado_em', 'updated_at']),
                'removed_at' => null,
            ]
        );
        $report[$isNew ? 'capitulos_criados' : 'capitulos_atualizados']++;

        if ($isNew) {
            $report['avisos'] += $this->notifyShelfUsers($book, $numero);
        }

        return $chapterId;
    }

    /** Passo 5: aviso de capítulo novo p/ quem tem o livro na estante. */
    private function notifyShelfUsers(Book $book, int $numero): int
    {
        $count = 0;
        foreach (UserBook::where('book_id', $book->id)->pluck('user_id') as $userId) {
            ReadingNotification::create([
                'user_id' => $userId,
                'type' => 'scriptorium_novo_capitulo',
                'payload' => ['book_id' => $book->id, 'titulo' => $book->title, 'capitulo' => $numero],
            ]);
            $count++;
        }

        return $count;
    }

    private function markMissingBooksRemoved(array $seenIds, array &$report): void
    {
        $missing = Book::where('source', 'scriptorium')->whereNull('removed_at')
            ->whereNotIn('scriptorium_book_id', $seenIds)->get();
        foreach ($missing as $book) {
            $book->update(['removed_at' => now()]);
            $report['capitulos_removidos'] += SyncedChapter::where('book_id', $book->id)
                ->whereNull('removed_at')->update(['removed_at' => now()]);
            $report['livros_removidos']++;
        }
    }

    private function applyTombstone(array $rem, array &$report): void
    {
        $livroId = (string) $this->field($rem, ['livro_id', 'id']);
        $capituloId = $this->field($rem, ['capitulo_id']);
        if ($capituloId) {
            $report['capitulos_removidos'] += SyncedChapter::where('scriptorium_chapter_id', (string) $capituloId)
                ->whereNull('removed_at')->update(['removed_at' => now()]);

            return;
        }
        $book = Book::where('scriptorium_book_id', $livroId)->first();
        if ($book && ! $book->removed_at) {
            $book->update(['removed_at' => now()]);
            $report['capitulos_removidos'] += SyncedChapter::where('book_id', $book->id)
                ->whereNull('removed_at')->update(['removed_at' => now()]);
            $report['livros_removidos']++;
        }
    }
}
