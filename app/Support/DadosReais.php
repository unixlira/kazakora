<?php

namespace App\Support;

/**
 * Nome e e-mail com cara de gente de verdade no checkout (Lira, 01/12/2026:
 * entrou "A aaaaaaaaa" / "a@gmail.com" na identificação). A mesma regra roda
 * no navegador (CheckoutV2.vue: nomeReal/emailReal) e aqui, no servidor e
 * na captura dos leads de carrinho abandonado (LeadsDoCheckout).
 */
class DadosReais
{
    /** Provedores com tamanho mínimo do usuário (antes do @). */
    private const MINIMO_POR_PROVEDOR = ['gmail.com' => 6, 'googlemail.com' => 6];

    /** Domínios de teste que os testes automáticos usam e não barram aqui. */
    private const DOMINIOS_DE_TESTE = ['example.com', 'teste.com', 'test.com'];

    /** Nome e sobrenome: 2+ palavras só com letras, 1ª e última com 2+ letras, sem "aaa". */
    public static function nome(?string $nome): bool
    {
        $nome = trim(preg_replace('/\s+/u', ' ', (string) $nome));
        $palavras = $nome === '' ? [] : explode(' ', $nome);
        if (count($palavras) < 2) {
            return false;
        }

        foreach ($palavras as $palavra) {
            if (! preg_match("/^\p{L}[\p{L}'’.\-]*$/u", $palavra)) {
                return false;
            }
        }

        $letras = fn (string $p) => mb_strlen(preg_replace("/[^\p{L}]/u", '', $p));
        if ($letras($palavras[0]) < 2 || $letras(end($palavras)) < 2) {
            return false;
        }

        // Três letras iguais seguidas ("aaa") não existem em nome brasileiro.
        return ! preg_match('/(\p{L})\1\1/iu', $nome);
    }

    /** Formato de e-mail, sem temporário, sem domínio digitado errado, sem "aaaa@" nem Gmail curto demais. */
    public static function email(?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        [$usuario, $dominio] = explode('@', $email, 2);
        $base = explode('+', $usuario)[0];

        // E-mail temporário e erro de digitação (gmial.com...): mesmas listas do formulário de materiais.
        $descartaveis = array_diff(\App\Modules\Materiais\Support\EmailDeLead::DESCARTAVEIS, self::DOMINIOS_DE_TESTE);
        if (in_array($dominio, $descartaveis, true) || isset(\App\Modules\Materiais\Support\EmailDeLead::DIGITACAO[$dominio])) {
            return false;
        }

        // Um caractere só repetido ("aaaa@...").
        if (preg_match('/^(.)\1*$/u', str_replace('.', '', $base))) {
            return false;
        }

        $minimo = self::MINIMO_POR_PROVEDOR[$dominio] ?? 1;

        return mb_strlen(str_replace('.', '', $base)) >= $minimo;
    }
}
