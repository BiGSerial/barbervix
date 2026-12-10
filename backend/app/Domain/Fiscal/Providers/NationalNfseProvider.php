<?php

namespace App\Domain\Fiscal\Providers;

use App\Domain\Fiscal\Certificates\CertificateVault;
use App\Domain\Fiscal\Nfse\SafeXml;
use App\Exceptions\BusinessRuleException;
use App\Models\FiscalCertificate;
use App\Models\NfseAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * NFS-e Nacional (Sistema Nacional NFS-e): SEFIN (emissão, consulta, eventos), ADN (distribuição
 * por NSU) e parametrização municipal. Contratos: Manual de Contribuintes da API SEFIN (v1.0,
 * 17/03/2025), Manual do ADN para contribuintes (v1.1) e os modelos de resposta publicados.
 *
 * Segurança: mTLS com o certificado A1 da empresa (arquivos temporários 0600 apagados em
 * seguida), TLS verificado, sem redirecionamento, só hosts oficiais, tempo-limite curto, sem nova
 * tentativa automática de POST (um POST sem resposta vira "unknown" e é resolvido por consulta).
 */
final class NationalNfseProvider implements FiscalProvider
{
    private ?string $documentId = null;

    public function forDocument(?string $documentId): static
    {
        $clone = clone $this;
        $clone->documentId = $documentId;

        return $clone;
    }

    public function submitDps(FiscalCertificate $certificate, string $environment, string $signedDpsXml): ProviderResponse
    {
        return $this->call($certificate, $environment, 'submit', 'sefin', 'POST', '/nfse', ['dpsXmlGZipB64' => SafeXml::toGzipB64($signedDpsXml)],
            function (Response $r, array $body) use ($environment) {
                $status = $r->status();
                if (in_array($status, [200, 201], true)) {
                    $key = (string) ($body['chaveAcesso'] ?? '');
                    $xml = (string) ($body['nfseXmlGZipB64'] ?? '');
                    if (! self::validKey($key) || $xml === '') {
                        return new ProviderResponse('unknown', $status, [], [['code' => 'resposta_incompleta', 'message' => 'Resposta sem chave de acesso ou XML da NFS-e.']]);
                    }
                    if (! self::sameEnvironment($body, $environment)) {
                        return new ProviderResponse('unknown', $status, [], [['code' => 'ambiente_divergente', 'message' => 'O ambiente da resposta não é o configurado.']]);
                    }

                    return new ProviderResponse('ok', $status, ['access_key' => $key, 'nfse_xml' => SafeXml::fromGzipB64($xml),
                        'processed_at' => $body['dataHoraProcessamento'] ?? null], [], self::messages($body, 'alertas'));
                }
                if (in_array($status, [400, 403, 422], true) && self::messages($body, 'erros') !== []) {
                    return new ProviderResponse('rejected', $status, [], self::messages($body, 'erros'), self::messages($body, 'alertas'));
                }
                if ($status === 401) {
                    return new ProviderResponse('error', $status, [], self::messages($body, 'erros') ?: [['code' => 'nao_autorizado', 'message' => 'Certificado não aceito pelo Sistema Nacional.']]);
                }

                return new ProviderResponse('unknown', $status, [], self::messages($body, 'erros'));
            });
    }

    public function findByDps(FiscalCertificate $certificate, string $environment, string $dpsId): ProviderResponse
    {
        if (! preg_match('/^DPS[0-9]{7}(1[0-9]{14}|2[0-9A-Z]{14})[0-9]{20}$/', $dpsId)) {
            throw new BusinessRuleException('nfse_invalid_dps_id', 'Identificador da DPS inválido.', 422);
        }

        return $this->call($certificate, $environment, 'find_dps', 'sefin', 'GET', '/dps/'.$dpsId, null, function (Response $r, array $body) {
            $key = (string) ($body['chaveAcesso'] ?? '');
            if ($r->status() === 200 && self::validKey($key)) {
                return new ProviderResponse('ok', 200, ['access_key' => $key]);
            }

            return self::readFailure($r, $body);
        });
    }

    public function getNfse(FiscalCertificate $certificate, string $environment, string $accessKey): ProviderResponse
    {
        self::assertKey($accessKey);

        return $this->call($certificate, $environment, 'get_nfse', 'sefin', 'GET', '/nfse/'.$accessKey, null, function (Response $r, array $body) {
            $xml = (string) ($body['nfseXmlGZipB64'] ?? '');
            if ($r->status() === 200 && $xml !== '') {
                return new ProviderResponse('ok', 200, ['nfse_xml' => SafeXml::fromGzipB64($xml)]);
            }

            return self::readFailure($r, $body);
        });
    }

    public function registerEvent(FiscalCertificate $certificate, string $environment, string $accessKey, string $signedRequestXml): ProviderResponse
    {
        self::assertKey($accessKey);

        return $this->call($certificate, $environment, 'event', 'sefin', 'POST', '/nfse/'.$accessKey.'/eventos',
            ['pedidoRegistroEventoXmlGZipB64' => SafeXml::toGzipB64($signedRequestXml)], function (Response $r, array $body) {
                $status = $r->status();
                $xml = (string) ($body['eventoXmlGZipB64'] ?? '');
                if (in_array($status, [200, 201], true) && $xml !== '') {
                    return new ProviderResponse('ok', $status, ['event_xml' => SafeXml::fromGzipB64($xml)], [], self::messages($body, 'alertas'));
                }
                if (in_array($status, [400, 403, 422], true) && self::messages($body, 'erros') !== []) {
                    return new ProviderResponse('rejected', $status, [], self::messages($body, 'erros'));
                }
                if ($status === 401) {
                    return new ProviderResponse('error', $status, [], self::messages($body, 'erros') ?: [['code' => 'nao_autorizado', 'message' => 'Certificado não aceito pelo Sistema Nacional.']]);
                }

                return new ProviderResponse('unknown', $status, [], self::messages($body, 'erros'));
            });
    }

    public function getEvent(FiscalCertificate $certificate, string $environment, string $accessKey, string $type, int $sequence): ProviderResponse
    {
        self::assertKey($accessKey);
        if (! preg_match('/^[0-9]{6}$/', $type) || $sequence < 1 || $sequence > 999) {
            throw new BusinessRuleException('nfse_invalid_event', 'Evento inválido.', 422);
        }

        return $this->call($certificate, $environment, 'get_event', 'sefin', 'GET', '/nfse/'.$accessKey.'/eventos/'.$type.'/'.$sequence, null, function (Response $r, array $body) {
            $xml = (string) ($body['eventoXmlGZipB64'] ?? '');
            if ($r->status() === 200 && $xml !== '') {
                return new ProviderResponse('ok', 200, ['event_xml' => SafeXml::fromGzipB64($xml)]);
            }

            return self::readFailure($r, $body);
        });
    }

    public function distribution(FiscalCertificate $certificate, string $environment, int $nsu, ?string $cnpj = null): ProviderResponse
    {
        $query = ['lote' => 'true'] + ($cnpj !== null ? ['cnpjConsulta' => $cnpj] : []);

        return $this->call($certificate, $environment, 'distribution', 'adn', 'GET', '/DFe/'.max(0, $nsu).'?'.http_build_query($query), null, function (Response $r, array $body) {
            $status = (string) ($body['StatusProcessamento'] ?? '');
            $errors = self::messages($body, 'erros');
            $none = ['E2220', 'E2230', 'E2240', 'E2241'];
            if ($status === 'NENHUM_DOCUMENTO_LOCALIZADO' || ($r->status() === 404 && $errors !== [] && array_diff(array_column($errors, 'code'), $none) === [])) {
                return new ProviderResponse('ok', $r->status(), ['documents' => []]);
            }
            if ($status === 'DOCUMENTOS_LOCALIZADOS' && $r->status() === 200) {
                $docs = [];
                foreach ((array) ($body['LoteDFe'] ?? []) as $item) {
                    if (! is_array($item) || ! is_numeric($item['NSU'] ?? null) || ! is_string($item['ArquivoXml'] ?? null)) {
                        return new ProviderResponse('unknown', 200, [], [['code' => 'documento_ilegivel', 'message' => 'Item da distribuição sem NSU ou arquivo.']]);
                    }
                    $docs[] = [
                        'nsu' => (int) $item['NSU'], 'access_key' => self::validKey((string) ($item['ChaveAcesso'] ?? '')) ? (string) $item['ChaveAcesso'] : null,
                        'type' => mb_substr((string) ($item['TipoDocumento'] ?? 'NENHUM'), 0, 30), 'event_type' => isset($item['TipoEvento']) ? mb_substr((string) $item['TipoEvento'], 0, 60) : null,
                        'xml' => SafeXml::fromDistribution($item['ArquivoXml']), 'generated_at' => $item['DataHoraGeracao'] ?? null,
                    ];
                }
                usort($docs, fn ($a, $b) => $a['nsu'] <=> $b['nsu']);

                return new ProviderResponse('ok', 200, ['documents' => $docs], [], self::messages($body, 'alertas'));
            }
            if ($status === 'REJEICAO' || ($r->status() >= 400 && $r->status() < 500 && $errors !== [])) {
                return new ProviderResponse($r->status() === 401 ? 'error' : 'rejected', $r->status(), [], $errors);
            }

            return new ProviderResponse('unknown', $r->status(), [], $errors);
        });
    }

    public function municipalAgreement(FiscalCertificate $certificate, string $environment, string $cityIbge): ProviderResponse
    {
        if (! preg_match('/^[0-9]{7}$/', $cityIbge)) {
            throw new BusinessRuleException('nfse_invalid_city', 'Código IBGE inválido.', 422);
        }

        return $this->call($certificate, $environment, 'parameters', 'parameters', 'GET', '/'.$cityIbge.'/convenio', null, function (Response $r, array $body) {
            $p = $body['parametrosConvenio'] ?? null;
            if ($r->status() === 200 && is_array($p)) {
                return new ProviderResponse('ok', 200, ['agreement' => array_intersect_key($p, array_flip([
                    'tipoConvenio', 'aderenteAmbienteNacional', 'aderenteEmissorNacional', 'situacaoEmissaoPadraoContribuintesRFB', 'aderenteMAN', 'permiteAproveitametoDeCreditos',
                ]))]);
            }

            return self::readFailure($r, $body);
        });
    }

    /**
     * @param  array<string, string>|null  $json
     * @param  callable(Response, array<string, mixed>): ProviderResponse  $interpret
     */
    private function call(FiscalCertificate $certificate, string $environment, string $operation, string $service, string $method, string $path, ?array $json, callable $interpret): ProviderResponse
    {
        $base = self::baseUrl($environment, $service);
        $started = hrtime(true);
        try {
            $result = CertificateVault::withFiles($certificate, function (string $certFile, string $keyFile) use ($base, $path, $method, $json, $interpret) {
                $request = Http::withOptions([
                    'cert' => $certFile, 'ssl_key' => $keyFile, 'verify' => true, 'allow_redirects' => false,
                    'connect_timeout' => (int) config('fiscal.nfse.connect_timeout', 10),
                ])->timeout((int) config('fiscal.nfse.timeout', 30))->acceptJson()->withUserAgent('BarberVix-NFSe/1.0');
                $response = $method === 'POST' ? $request->asJson()->post($base.$path, $json ?? []) : $request->get($base.$path);
                if (strlen($response->body()) > (int) config('fiscal.nfse.max_response_bytes')) {
                    return new ProviderResponse('unknown', $response->status(), [], [['code' => 'resposta_grande', 'message' => 'Resposta acima do limite.']]);
                }
                $body = $response->json();

                return $interpret($response, is_array($body) ? $body : []);
            });
        } catch (ConnectionException) {
            $result = new ProviderResponse('unknown', null, [], [['code' => 'tempo_esgotado', 'message' => 'Sem resposta do Sistema Nacional (rede ou tempo-limite).']]);
        } catch (BusinessRuleException $e) {
            throw $e;
        } catch (Throwable $e) {
            $result = new ProviderResponse('unknown', null, [], [['code' => 'resposta_ilegivel', 'message' => 'Resposta do Sistema Nacional ilegível.']]);
            report($e);
        }
        NfseAttempt::query()->create([
            'document_id' => $this->documentId, 'fiscal_entity_id' => $certificate->fiscal_entity_id, 'operation' => $operation, 'environment' => $environment,
            'http_status' => $result->httpStatus, 'outcome' => $result->outcome, 'codes' => mb_substr($result->codes(), 0, 200) ?: null,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);

        return $result;
    }

    public static function baseUrl(string $environment, string $service): string
    {
        if (! config('fiscal.nfse.transmission_enabled')) {
            throw new BusinessRuleException('nfse_transmission_disabled', 'A comunicação com o Sistema Nacional da NFS-e está desligada neste servidor.', 409);
        }
        if (! in_array($environment, ['homologation', 'production'], true) || ($environment === 'production' && ! config('fiscal.nfse.production_enabled'))) {
            throw new BusinessRuleException('fiscal_environment_mismatch', 'Ambiente de produção não habilitado neste servidor.', 409);
        }
        $url = (string) config("fiscal.nfse.endpoints.$environment.$service");
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || ! in_array($parts['host'] ?? '', (array) config('fiscal.nfse.allowed_hosts'), true)) {
            throw new BusinessRuleException('nfse_endpoint_not_allowed', 'Endereço do Sistema Nacional fora da lista oficial.', 500);
        }

        return rtrim($url, '/');
    }

    /** @param  array<string, mixed>  $body */
    private static function readFailure(Response $r, array $body): ProviderResponse
    {
        $errors = self::messages($body, 'erros');

        return match (true) {
            $r->status() === 404 => new ProviderResponse('not_found', 404, [], $errors),
            $r->status() === 401 => new ProviderResponse('error', 401, [], $errors ?: [['code' => 'nao_autorizado', 'message' => 'Certificado não aceito.']]),
            $r->status() >= 400 && $r->status() < 500 => new ProviderResponse('rejected', $r->status(), [], $errors),
            default => new ProviderResponse('unknown', $r->status(), [], $errors),
        };
    }

    /**
     * Mensagens de processamento: SEFIN usa "erros"/"alertas" com codigo/descricao; o ADN usa
     * "Erros"/"Alertas" com Codigo/Descricao. Sem "complemento", que pode repetir dados do XML.
     *
     * @param  array<string, mixed>  $body
     * @return list<array{code: string, message: string}>
     */
    private static function messages(array $body, string $key): array
    {
        $list = $body[$key] ?? $body[ucfirst($key)] ?? [];
        $out = [];
        foreach (is_array($list) ? $list : [] as $m) {
            if (! is_array($m)) {
                continue;
            }
            $m = array_change_key_case($m);
            $out[] = ['code' => mb_substr((string) ($m['codigo'] ?? 'sem_codigo'), 0, 20), 'message' => mb_substr((string) ($m['descricao'] ?? $m['mensagem'] ?? ''), 0, 300)];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $body */
    private static function sameEnvironment(array $body, string $environment): bool
    {
        $amb = $body['tipoAmbiente'] ?? null;

        return $amb === null || (string) $amb === ($environment === 'production' ? '1' : '2');
    }

    public static function validKey(string $key): bool
    {
        return (bool) preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]$/', $key);
    }

    private static function assertKey(string $key): void
    {
        if (! self::validKey($key)) {
            throw new BusinessRuleException('nfse_invalid_access_key', 'Chave de acesso inválida.', 422);
        }
    }
}
