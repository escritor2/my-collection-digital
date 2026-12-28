<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mescla Scriptorium -> Meu Acervo (Passos 2 a 5).
 * Aditiva: não apaga dado nenhum. Anotações/posições existentes ficam intactas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->string('source', 32)->default('manual')->index(); // manual|scriptorium
            $table->string('scriptorium_book_id', 64)->nullable()->unique();
            $table->string('scriptorium_author_id', 64)->nullable()->index();
            $table->unsignedInteger('chapters_count')->default(0);
            $table->timestamp('scriptorium_updated_at')->nullable();
            $table->timestamp('removed_at')->nullable(); // despublicado no Scriptorium
            // Livro sincronizado não tem "criador" local.
            $table->foreignId('created_by')->nullable()->change();
            // Título+autor iguais podem existir em origens diferentes; a unicidade
            // passa a ser scriptorium_book_id (sync) e continua valendo na prática
            // para cadastro manual via validação da aplicação.
            $table->dropUnique(['title', 'author']);
            $table->index(['title', 'author']);
        });

        Schema::create('synced_chapters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained('books')->cascadeOnDelete();
            $table->string('scriptorium_book_id', 64)->index();
            $table->string('scriptorium_chapter_id', 64)->unique();
            $table->unsignedInteger('number');
            $table->string('title')->nullable();
            $table->longText('content')->nullable(); // texto corrido
            $table->json('paragraphs')->nullable();  // [string] p/ posição por parágrafo
            $table->unsignedInteger('word_count')->default(0);
            $table->string('content_hash', 64)->nullable(); // sha256 p/ sync idempotente
            $table->timestamp('published_at')->nullable();
            $table->timestamp('scriptorium_updated_at')->nullable();
            $table->timestamp('removed_at')->nullable(); // despublicado: some da leitura, anotações ficam
            $table->timestamps();
            $table->unique(['book_id', 'number']);
            $table->index(['book_id', 'removed_at', 'number']);
        });

        Schema::create('scriptorium_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('scriptorium_user_id', 64)->nullable()->unique();
            $table->string('link_code_hash', 64)->nullable(); // sha256 do código, nunca o código
            $table->timestamp('link_code_expires_at')->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('scriptorium_sync_state', function (Blueprint $table) {
            $table->id();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_status', 32)->nullable(); // ok|erro
            $table->text('last_error')->nullable();
            $table->json('last_report')->nullable();
            $table->timestamps();
        });

        // Posição de leitura ganha o formato "chapter" (locator {chapter, paragraph}).
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE reader_positions MODIFY format ENUM('pdf','epub','chapter') NOT NULL");
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE reader_positions DROP CONSTRAINT IF EXISTS reader_positions_format_check');
            DB::statement("ALTER TABLE reader_positions ADD CONSTRAINT reader_positions_format_check CHECK (format IN ('pdf','epub','chapter'))");
        }
        // sqlite: enum vira varchar com check apenas em criação nova; em base de
        // teste recriada do zero a migration original ainda limita pdf/epub.
        // Se os testes usarem sqlite, trocar a migration original p/ incluir
        // 'chapter' ou rodar a suíte em mysql/pgsql. Documentado no README.
    }

    public function down(): void
    {
        Schema::dropIfExists('scriptorium_sync_state');
        Schema::dropIfExists('scriptorium_links');
        Schema::dropIfExists('synced_chapters');
        Schema::table('books', function (Blueprint $table) {
            $table->dropColumn(['source', 'scriptorium_book_id', 'scriptorium_author_id',
                'chapters_count', 'scriptorium_updated_at', 'removed_at']);
        });
        // Não restaura unique(title,author) nem created_by NOT NULL: pode haver
        // livros sincronizados que violariam as duas regras. Reversão manual.
    }
};
