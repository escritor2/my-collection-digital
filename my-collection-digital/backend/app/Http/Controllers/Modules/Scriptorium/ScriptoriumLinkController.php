<?php

namespace App\Http\Controllers\Modules\Scriptorium;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\ScriptoriumLink;
use App\Models\UserBook;
use App\Services\Modules\Scriptorium\ScriptoriumClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Ligação de conta por código (Passo 4). Nenhuma senha viaja.
 * 1) Acervo gera código curto, guarda só o sha256.
 * 2) Usuário confirma o código logado no Scriptorium.
 * 3) Acervo descobre a confirmação por callback servidor-servidor
 *    (POST /api/scriptorium/vinculo/callback, header X-Acervo-Key) OU
 *    consultando o estado no Scriptorium ao abrir a tela (poll).
 */
class ScriptoriumLinkController extends Controller
{
    public function __construct(private readonly ScriptoriumClient $client) {}

    public function gerarCodigo()
    {
        $codigo = strtoupper(Str::random(4).'-'.Str::random(4));
        $link = ScriptoriumLink::updateOrCreate(['user_id' => Auth::id()], [
            'link_code_hash' => hash('sha256', $codigo),
            'link_code_expires_at' => now()->addMinutes((int) config('scriptorium.link_code_ttl_minutes', 15)),
        ]);

        return response()->json(['data' => [
            'codigo' => $codigo, // mostrado uma vez; no banco fica só o hash
            'expira_em' => $link->link_code_expires_at,
            'vinculado' => $link->isLinked(),
        ]]);
    }

    public function estado()
    {
        $link = ScriptoriumLink::where('user_id', Auth::id())->first();
        if ($link && ! $link->isLinked() && $link->link_code_hash
            && $link->link_code_expires_at?->isFuture()) {
            $remote = $this->client->estadoVinculo($link->link_code_hash);
            $remoteId = $remote['usuario_id'] ?? $remote['scriptorium_user_id'] ?? null;
            if ($remoteId) {
                $link->update(['scriptorium_user_id' => (string) $remoteId,
                    'linked_at' => now(), 'link_code_hash' => null, 'link_code_expires_at' => null]);
            }
        }

        return response()->json(['data' => [
            'vinculado' => (bool) $link?->isLinked(),
            'scriptorium_user_id' => $link?->scriptorium_user_id,
            'vinculado_em' => $link?->linked_at,
        ]]);
    }

    /** Callback servidor-servidor do Scriptorium (fora do auth:sanctum). */
    public function callback(Request $request)
    {
        $key = (string) config('scriptorium.api_key');
        abort_unless($key !== '' && hash_equals($key, (string) $request->header('X-Acervo-Key')), 403);
        $data = $request->validate([
            'codigo_hash' => ['required', 'string', 'size:64'],
            'usuario_id' => ['required', 'string', 'max:64'],
        ]);
        $link = ScriptoriumLink::where('link_code_hash', $data['codigo_hash'])
            ->where('link_code_expires_at', '>', now())->firstOrFail();
        $link->update(['scriptorium_user_id' => $data['usuario_id'], 'linked_at' => now(),
            'link_code_hash' => null, 'link_code_expires_at' => null]);

        return response()->json(['message' => 'Conta ligada']);
    }

    public function desvincular()
    {
        ScriptoriumLink::where('user_id', Auth::id())->delete();

        return response()->json(['message' => 'Conta desligada']);
    }

    // ---- Espelhos p/ o Scriptorium (comentário/avaliação moram lá) ----

    private function linkedBook(int $userBookId): array
    {
        $userBook = UserBook::with('book')->where('id', $userBookId)
            ->where('user_id', Auth::id())->firstOrFail();
        abort_unless($userBook->book?->source === 'scriptorium', 404);
        $link = ScriptoriumLink::where('user_id', Auth::id())->first();
        abort_unless($link?->isLinked(), 409, 'Ligue sua conta do Scriptorium primeiro');

        return [$userBook, $link];
    }

    public function progresso(Request $request, int $userBookId)
    {
        [$userBook, $link] = $this->linkedBook($userBookId);
        $data = $request->validate([
            'capitulo' => ['required', 'integer', 'min:1'],
            'paragrafo' => ['required', 'integer', 'min:0'],
        ]);
        $ok = $this->client->sincronizarProgresso($link->scriptorium_user_id,
            $userBook->book->scriptorium_book_id, $data['capitulo'], $data['paragrafo']);

        return response()->json(['data' => ['sincronizado' => $ok !== null]]);
    }

    public function comentar(Request $request, int $userBookId)
    {
        [$userBook, $link] = $this->linkedBook($userBookId);
        $data = $request->validate([
            'texto' => ['required', 'string', 'max:4000'],
            'capitulo' => ['nullable', 'integer', 'min:1'],
        ]);
        $result = $this->client->comentar($link->scriptorium_user_id,
            $userBook->book->scriptorium_book_id, $data['capitulo'] ?? null, $data['texto']);
        abort_if($result === null, 502, 'Scriptorium não aceitou o comentário agora');

        return response()->json(['data' => $result], 201);
    }

    public function avaliar(Request $request, int $userBookId)
    {
        [$userBook, $link] = $this->linkedBook($userBookId);
        $data = $request->validate(['estrelas' => ['required', 'integer', 'min:1', 'max:5']]);
        $userBook->update(['rating' => $data['estrelas']]); // espelho local p/ estante
        $result = $this->client->avaliar($link->scriptorium_user_id,
            $userBook->book->scriptorium_book_id, $data['estrelas']);

        return response()->json(['data' => ['sincronizado' => $result !== null, 'estrelas' => $data['estrelas']]]);
    }
}
