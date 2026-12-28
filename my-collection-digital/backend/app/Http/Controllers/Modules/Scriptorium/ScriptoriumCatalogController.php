<?php

namespace App\Http\Controllers\Modules\Scriptorium;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\ReadingNotification;
use App\Models\ScriptoriumLink;
use App\Models\SyncedChapter;
use App\Models\UserBook;
use App\Services\Modules\Scriptorium\ScriptoriumClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Catálogo Scriptorium + leitor por capítulo. Tudo atrás de auth:sanctum. */
class ScriptoriumCatalogController extends Controller
{
    public function __construct(private readonly ScriptoriumClient $client) {}

    public function catalogo(Request $request)
    {
        $shelfIds = UserBook::where('user_id', Auth::id())->pluck('book_id');
        $books = Book::where('source', 'scriptorium')->whereNull('removed_at')
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('title', 'like', '%'.$request->q.'%')
                ->orWhere('author', 'like', '%'.$request->q.'%')))
            ->orderByDesc('scriptorium_updated_at')->paginate(24);

        $books->getCollection()->transform(fn (Book $b) => [
            'id' => $b->id, 'titulo' => $b->title, 'autor' => $b->author,
            'sinopse' => $b->description, 'capa' => $b->cover_url,
            'generos' => $b->categories, 'capitulos' => $b->chapters_count,
            'atualizado_em' => $b->scriptorium_updated_at,
            'na_estante' => $shelfIds->contains($b->id),
        ]);

        return response()->json($books);
    }

    public function adicionarEstante(Book $book)
    {
        abort_unless($book->source === 'scriptorium' && ! $book->removed_at, 404);
        $userBook = UserBook::firstOrCreate(
            ['user_id' => Auth::id(), 'book_id' => $book->id],
            ['status' => 'quero_ler']
        );
        $this->mirrorShelf($book, true);

        return response()->json(['data' => $userBook->load('book')], $userBook->wasRecentlyCreated ? 201 : 200);
    }

    public function removerEstante(Book $book)
    {
        UserBook::where('user_id', Auth::id())->where('book_id', $book->id)->delete();
        $this->mirrorShelf($book, false);

        return response()->json(['message' => 'Removido da estante']);
    }

    private function mirrorShelf(Book $book, bool $naEstante): void
    {
        $link = ScriptoriumLink::where('user_id', Auth::id())->first();
        if ($link?->isLinked() && $book->scriptorium_book_id) {
            $this->client->sincronizarEstante($link->scriptorium_user_id, $book->scriptorium_book_id, $naEstante);
        }
    }

    /** Lista de capítulos (sem texto) de um livro da estante do usuário. */
    public function capitulos(int $userBookId)
    {
        $userBook = $this->requireChapterBook($userBookId);
        $chapters = SyncedChapter::where('book_id', $userBook->book_id)->available()
            ->orderBy('number')
            ->get(['id', 'number', 'title', 'word_count', 'published_at', 'scriptorium_updated_at']);

        return response()->json(['data' => [
            'user_book' => $userBook->load('book'),
            'capitulos' => $chapters,
        ]]);
    }

    public function capitulo(int $userBookId, int $numero)
    {
        $userBook = $this->requireChapterBook($userBookId);
        $chapter = SyncedChapter::where('book_id', $userBook->book_id)
            ->where('number', $numero)->available()->firstOrFail();
        $numbers = SyncedChapter::where('book_id', $userBook->book_id)->available()
            ->orderBy('number')->pluck('number');
        $idx = $numbers->search($numero);

        // Contador de leituras do Scriptorium (Passo 4): best-effort, não bloqueia.
        $link = ScriptoriumLink::where('user_id', Auth::id())->first();
        if ($userBook->book->scriptorium_book_id) {
            $this->client->registrarLeitura(
                $userBook->book->scriptorium_book_id, $numero,
                $link?->isLinked() ? $link->scriptorium_user_id : null
            );
        }

        return response()->json(['data' => [
            'capitulo' => $chapter,
            'anterior' => $idx > 0 ? $numbers[$idx - 1] : null,
            'proximo' => $idx < $numbers->count() - 1 ? $numbers[$idx + 1] : null,
            'total' => $numbers->count(),
        ]]);
    }

    /** Passo 5: novidades (avisos de capítulo novo) do usuário. */
    public function novidades()
    {
        $items = ReadingNotification::where('user_id', Auth::id())
            ->where('type', 'scriptorium_novo_capitulo')
            ->orderByDesc('created_at')->limit(50)->get();

        return response()->json(['data' => $items]);
    }

    public function marcarNovidadesLidas()
    {
        ReadingNotification::where('user_id', Auth::id())
            ->where('type', 'scriptorium_novo_capitulo')->whereNull('sent_at')
            ->update(['sent_at' => now()]);

        return response()->json(['message' => 'ok']);
    }

    private function requireChapterBook(int $userBookId): UserBook
    {
        $userBook = UserBook::with('book')->where('id', $userBookId)
            ->where('user_id', Auth::id())->firstOrFail();
        abort_unless($userBook->book?->source === 'scriptorium', 404, 'Livro não é do Scriptorium');

        return $userBook;
    }
}
