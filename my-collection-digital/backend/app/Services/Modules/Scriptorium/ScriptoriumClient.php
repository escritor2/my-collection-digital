<?php

namespace App\Services\Modules\Scriptorium;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente da API do Acervo no Scriptorium.
 * Contrato assumido (Passo 1): GET /api/acervo/livros, /livros/{id},
 * /livros/{id}/capitulos/{numero}, /novidades?desde=, header X-Acervo-Key.
 * Escrita (Passo 4) ainda NÃO existe nesse contrato: os métodos de escrita
 * abaixo chamam as rotas propostas no README da entrega e falham de forma
 * controlada (retornam null) enquanto o Scriptorium não as implementar.
 */
class ScriptoriumClient
{
    public function configured(): bool
    {
        return filled(config('scriptorium.base_url')) && filled(config('scriptorium.api_key'));
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Scriptorium não configurado: defina SCRIPTORIUM_BASE_URL e SCRIPTORIUM_API_KEY no .env do servidor.');
        }

        return Http::baseUrl(config('scriptorium.base_url'))
            ->withHeaders(['X-Acervo-Key' => config('scriptorium.api_key'), 'Accept' => 'application/json'])
            ->timeout((int) config('scriptorium.timeout', 20))
            ->retry(2, 500, throw: false);
    }

    /** Normaliza {data:[...]} ou [...] puro. */
    private function listFrom(mixed $json): array
    {
        if (is_array($json) && array_is_list($json)) {
            return $json;
        }

        return $json['data'] ?? $json['livros'] ?? $json['items'] ?? [];
    }

    private function objectFrom(mixed $json): array
    {
        return is_array($json) ? ($json['data'] ?? $json) : [];
    }

    public function livros(): array
    {
        $r = $this->http()->get('/api/acervo/livros');
        $r->throw();

        return $this->listFrom($r->json());
    }

    public function livro(string $id): array
    {
        $r = $this->http()->get('/api/acervo/livros/'.urlencode($id));
        $r->throw();

        return $this->objectFrom($r->json());
    }

    public function capitulo(string $livroId, int $numero): array
    {
        $r = $this->http()->get('/api/acervo/livros/'.urlencode($livroId).'/capitulos/'.$numero);
        $r->throw();

        return $this->objectFrom($r->json());
    }

    /** @return array{livros:array, removidos:array} removidos = tombstones, se a API enviar. */
    public function novidades(?string $desdeIso): array
    {
        $r = $this->http()->get('/api/acervo/novidades', array_filter(['desde' => $desdeIso]));
        $r->throw();
        $json = $r->json() ?? [];

        return [
            'livros' => $this->listFrom($json),
            'removidos' => $json['removidos'] ?? $json['data']['removidos'] ?? [],
        ];
    }

    // ---- Escrita (Passo 4): rotas PROPOSTAS, ver README "Divergências" ----
    // Todas retornam null em 404/501 (rota ainda não existe) em vez de quebrar
    // a leitura local. Erros de rede também viram null: o Acervo segue sozinho.

    private function write(string $method, string $path, array $payload): ?array
    {
        if (! $this->configured()) {
            return null;
        }
        try {
            $r = $this->http()->{$method}($path, $payload);
            if (in_array($r->status(), [404, 405, 501], true)) {
                return null;
            }
            $r->throw();

            return $this->objectFrom($r->json());
        } catch (\Throwable) {
            return null;
        }
    }

    /** Scriptorium confirma o código logado e devolve o id do usuário lá. */
    public function confirmarVinculo(string $codigo): ?array
    {
        return $this->write('post', '/api/acervo/vinculo/confirmar', ['codigo' => $codigo]);
    }

    public function estadoVinculo(string $codigoHash): ?array
    {
        return $this->write('get', '/api/acervo/vinculo/estado', ['codigo_hash' => $codigoHash]);
    }

    public function sincronizarEstante(string $scriptoriumUserId, string $livroId, bool $naEstante, ?bool $favorito = null): ?array
    {
        return $this->write('post', '/api/acervo/estante', array_filter([
            'usuario_id' => $scriptoriumUserId, 'livro_id' => $livroId,
            'na_estante' => $naEstante, 'favorito' => $favorito,
        ], fn ($v) => $v !== null));
    }

    public function sincronizarProgresso(string $scriptoriumUserId, string $livroId, int $capitulo, int $paragrafo): ?array
    {
        return $this->write('post', '/api/acervo/progresso', [
            'usuario_id' => $scriptoriumUserId, 'livro_id' => $livroId,
            'capitulo' => $capitulo, 'paragrafo' => $paragrafo,
        ]);
    }

    public function comentar(string $scriptoriumUserId, string $livroId, ?int $capitulo, string $texto): ?array
    {
        return $this->write('post', '/api/acervo/comentarios', array_filter([
            'usuario_id' => $scriptoriumUserId, 'livro_id' => $livroId,
            'capitulo' => $capitulo, 'texto' => $texto,
        ], fn ($v) => $v !== null));
    }

    public function avaliar(string $scriptoriumUserId, string $livroId, int $estrelas): ?array
    {
        return $this->write('post', '/api/acervo/avaliacoes', [
            'usuario_id' => $scriptoriumUserId, 'livro_id' => $livroId, 'estrelas' => $estrelas,
        ]);
    }

    public function registrarLeitura(string $livroId, int $capitulo, ?string $scriptoriumUserId = null): ?array
    {
        return $this->write('post', '/api/acervo/leituras', array_filter([
            'livro_id' => $livroId, 'capitulo' => $capitulo, 'usuario_id' => $scriptoriumUserId,
        ], fn ($v) => $v !== null));
    }
}
