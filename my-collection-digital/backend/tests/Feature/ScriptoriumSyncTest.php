<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\ReaderAnnotation;
use App\Models\SyncedChapter;
use App\Models\User;
use App\Models\UserBook;
use App\Services\Modules\Scriptorium\ScriptoriumSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Dados 100% falsos, HTTP fake. Rodar: php artisan test --filter=ScriptoriumSyncTest
 * Atenção sqlite: a migration original limita reader_positions.format a
 * pdf/epub; se a suíte usa sqlite, incluir 'chapter' nela (ver README).
 */
class ScriptoriumSyncTest extends TestCase
{
    use RefreshDatabase;

    private array $livro = [
        'id' => 'livro-falso-1', 'titulo' => 'Livro de Teste', 'autor' => ['id' => 'autor-1', 'nome' => 'Autora Falsa'],
        'sinopse' => 'Sinopse falsa', 'capa' => null, 'genero' => 'Fantasia',
        'capitulos_count' => 2, 'atualizado_em' => '2026-12-27T10:00:00Z',
        'capitulos' => [
            ['id' => 'cap-1', 'numero' => 1, 'titulo' => 'Começo', 'status' => 'publicado',
                'paragrafos' => ['Era uma vez.', 'Fim do capítulo um.']],
            ['id' => 'cap-2', 'numero' => 2, 'titulo' => 'Meio', 'status' => 'publicado',
                'paragrafos' => ['Continuou.']],
            ['id' => 'cap-rascunho', 'numero' => 3, 'titulo' => 'Segredo', 'status' => 'rascunho',
                'paragrafos' => ['Não pode vazar.']],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['scriptorium.base_url' => 'https://scriptorium.exemplo.test',
            'scriptorium.api_key' => 'chave-falsa-de-teste']);
    }

    private array $livrosFake = [];

    private function fakeApi(array $livros): void
    {
        $this->livrosFake = $livros;
        Http::fake([
            '*/api/acervo/livros' => fn () => Http::response(['data' => $this->livrosFake]),
            '*/api/acervo/novidades*' => fn () => Http::response(['data' => $this->livrosFake, 'removidos' => []]),
        ]);
    }

    public function test_sync_cria_livro_e_capitulos_publicados_sem_rascunho(): void
    {
        $this->fakeApi([$this->livro]);
        app(ScriptoriumSyncService::class)->sync(full: true);

        $book = Book::where('scriptorium_book_id', 'livro-falso-1')->firstOrFail();
        $this->assertSame('scriptorium', $book->source);
        $this->assertSame(2, SyncedChapter::where('book_id', $book->id)->count());
        $this->assertDatabaseMissing('synced_chapters', ['scriptorium_chapter_id' => 'cap-rascunho']);
    }

    public function test_sync_duas_vezes_nao_duplica(): void
    {
        $this->fakeApi([$this->livro]);
        $sync = app(ScriptoriumSyncService::class);
        $sync->sync(full: true);
        $report = $sync->sync(full: true);

        $this->assertSame(1, Book::count());
        $this->assertSame(2, SyncedChapter::count());
        $this->assertSame(2, $report['capitulos_iguais']);
    }

    public function test_despublicar_marca_removido_sem_apagar_anotacao(): void
    {
        $this->fakeApi([$this->livro]);
        $sync = app(ScriptoriumSyncService::class);
        $sync->sync(full: true);

        $user = User::factory()->create();
        $book = Book::firstOrFail();
        $userBook = UserBook::create(['user_id' => $user->id, 'book_id' => $book->id, 'status' => 'lendo']);
        ReaderAnnotation::create(['user_id' => $user->id, 'user_book_id' => $userBook->id,
            'type' => 'note', 'locator' => ['chapter' => 2, 'paragraph' => 0], 'note' => 'minha nota']);

        $semCap2 = $this->livro;
        $semCap2['capitulos'] = [$this->livro['capitulos'][0]];
        $this->fakeApi([$semCap2]);
        $sync->sync(full: true);

        $cap2 = SyncedChapter::where('scriptorium_chapter_id', 'cap-2')->firstOrFail();
        $this->assertNotNull($cap2->removed_at);
        $this->assertDatabaseHas('reader_annotations', ['note' => 'minha nota']);
    }

    public function test_leitura_exige_login_e_catalogo_adiciona_estante(): void
    {
        $this->fakeApi([$this->livro]);
        app(ScriptoriumSyncService::class)->sync(full: true);
        $book = Book::firstOrFail();

        $this->getJson('/api/scriptorium/catalogo')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/scriptorium/catalogo/{$book->id}/estante")->assertCreated();
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/scriptorium/catalogo/{$book->id}/estante")->assertOk();
        $this->assertSame(1, UserBook::where('user_id', $user->id)->count());
    }
}
