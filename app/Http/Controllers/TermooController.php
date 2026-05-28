<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TermooController extends Controller
{
    private const TAMANHO_PALAVRA = 5;
    private const TENTATIVAS_MAXIMAS = 6;
    private const TEMPO_EXPIRACAO_MINUTOS = 120;

    public function iniciarJogo(): JsonResponse
    {
        $palavras = $this->palavrasDoDicionario();

        if (empty($palavras)) {
            return response()->json([
                'erro' => 'Dicionário de palavras não configurado.'
            ], 500);
        }

        $palavraSecreta = $palavras[array_rand($palavras)];
        $idJogo = (string) Str::uuid();

        Cache::put($this->cacheKey($idJogo), [
            'palavraSecreta' => $palavraSecreta,
            'palavraSecretaNormalizada' => $this->normalizarPalavra($palavraSecreta),
            'tentativasUsadas' => 0,
            'finalizado' => false,
        ], now()->addMinutes(self::TEMPO_EXPIRACAO_MINUTOS));

        return response()->json([
            'idJogo' => $idJogo,
            'tamanhoPalavra' => self::TAMANHO_PALAVRA,
            'tentativasMaximas' => self::TENTATIVAS_MAXIMAS,
        ], 200);
    }

    public function validarTentativa(Request $request): JsonResponse
    {
        $idJogo = $request->input('idJogo');
        $palavra = $request->input('palavra');

        if (!is_string($idJogo) || trim($idJogo) === '') {
            return response()->json([
                'erro' => 'O campo idJogo é obrigatório.'
            ], 400);
        }

        if (!is_string($palavra) || trim($palavra) === '') {
            return response()->json([
                'erro' => 'O campo palavra é obrigatório.'
            ], 400);
        }

        $palavraOriginal = mb_strtolower(trim($palavra), 'UTF-8');
        $palavraNormalizada = $this->normalizarPalavra($palavraOriginal);

        if (
            !preg_match('/^\p{L}+$/u', $palavraOriginal) ||
            mb_strlen($palavraNormalizada, 'UTF-8') !== self::TAMANHO_PALAVRA
        ) {
            return response()->json([
                'erro' => 'A palavra deve conter exatamente 5 letras.'
            ], 400);
        }

        $jogo = Cache::get($this->cacheKey($idJogo));

        if (!$jogo) {
            return response()->json([
                'erro' => 'Jogo não encontrado.'
            ], 404);
        }

        $tentativasRestantesAntes = self::TENTATIVAS_MAXIMAS - $jogo['tentativasUsadas'];

        if ($jogo['finalizado'] || $tentativasRestantesAntes <= 0) {
            return response()->json([
                'erro' => 'Este jogo já foi finalizado.'
            ], 400);
        }

        if (!$this->palavraExisteNoDicionario($palavraNormalizada)) {
            return response()->json([
                'resultado' => [],
                'venceu' => false,
                'tentativasRestantes' => $tentativasRestantesAntes,
                'palavraValida' => false,
            ], 200);
        }

        $resultado = $this->calcularResultado(
            $palavraOriginal,
            $palavraNormalizada,
            $jogo['palavraSecretaNormalizada']
        );

        $jogo['tentativasUsadas']++;

        $venceu = $palavraNormalizada === $jogo['palavraSecretaNormalizada'];
        $tentativasRestantes = max(0, self::TENTATIVAS_MAXIMAS - $jogo['tentativasUsadas']);

        if ($venceu || $tentativasRestantes === 0) {
            $jogo['finalizado'] = true;
        }

        Cache::put(
            $this->cacheKey($idJogo),
            $jogo,
            now()->addMinutes(self::TEMPO_EXPIRACAO_MINUTOS)
        );

        return response()->json([
            'resultado' => $resultado,
            'venceu' => $venceu,
            'tentativasRestantes' => $tentativasRestantes,
            'palavraValida' => true,
        ], 200);
    }

    private function calcularResultado(
        string $palavraOriginal,
        string $palavraNormalizada,
        string $palavraSecretaNormalizada
    ): array {
        $letrasOriginais = $this->separarLetras($palavraOriginal);
        $letrasTentativa = $this->separarLetras($palavraNormalizada);
        $letrasSecreta = $this->separarLetras($palavraSecretaNormalizada);

        $resultado = [];
        $sobrasDaPalavraSecreta = [];

        for ($i = 0; $i < self::TAMANHO_PALAVRA; $i++) {
            if ($letrasTentativa[$i] === $letrasSecreta[$i]) {
                $resultado[$i] = [
                    'letra' => $letrasOriginais[$i],
                    'status' => 'correta',
                ];
            } else {
                $resultado[$i] = [
                    'letra' => $letrasOriginais[$i],
                    'status' => 'ausente',
                ];

                $letraSecreta = $letrasSecreta[$i];
                $sobrasDaPalavraSecreta[$letraSecreta] = ($sobrasDaPalavraSecreta[$letraSecreta] ?? 0) + 1;
            }
        }

        for ($i = 0; $i < self::TAMANHO_PALAVRA; $i++) {
            if ($resultado[$i]['status'] === 'correta') {
                continue;
            }

            $letraTentativa = $letrasTentativa[$i];

            if (($sobrasDaPalavraSecreta[$letraTentativa] ?? 0) > 0) {
                $resultado[$i]['status'] = 'presente';
                $sobrasDaPalavraSecreta[$letraTentativa]--;
            }
        }

        return array_values($resultado);
    }

    private function palavraExisteNoDicionario(string $palavraNormalizada): bool
    {
        foreach ($this->palavrasDoDicionario() as $palavra) {
            if ($this->normalizarPalavra($palavra) === $palavraNormalizada) {
                return true;
            }
        }

        return false;
    }

    private function palavrasDoDicionario(): array
    {
        $palavras = config('termoo.palavras', []);

        return array_values(array_filter($palavras, function ($palavra) {
            return is_string($palavra)
                && mb_strlen($this->normalizarPalavra($palavra), 'UTF-8') === self::TAMANHO_PALAVRA;
        }));
    }

    private function normalizarPalavra(string $palavra): string
    {
        return mb_strtolower(Str::ascii(trim($palavra)), 'UTF-8');
    }

    private function separarLetras(string $palavra): array
    {
        return preg_split('//u', $palavra, -1, PREG_SPLIT_NO_EMPTY);
    }

    private function cacheKey(string $idJogo): string
    {
        return 'termoo:jogo:' . $idJogo;
    }
}