<?php

declare(strict_types=1);

namespace Ghxst\Work;

final class TransporteCurl implements Transporte
{
    public function enviar(string $metodo, string $url, array $cabecalhos, string $corpo, float $tempoLimite): array
    {
        $ch = curl_init($url);
        $linhas = [];
        foreach ($cabecalhos as $nome => $valor) {
            $linhas[] = $nome.': '.$valor;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_HTTPHEADER => $linhas,
            CURLOPT_RETURNTRANSFER => true,
            // Sem seguir redirecionamento: a assinatura vale para um caminho só.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) min(5000, $tempoLimite * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($tempoLimite * 1000),
        ]);
        if ($metodo !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
        }
        $resposta = curl_exec($ch);
        if ($resposta === false) {
            $erro = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Sem resposta do GHXST Work: '.$erro);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $status, 'corpo' => (string) $resposta];
    }
}
