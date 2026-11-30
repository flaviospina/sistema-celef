<?php
// app/Import/LotteryImporter.php — grava os candidatos do sorteio da SEEDUC (já analisados pelo LotteryPdfParser)
declare(strict_types=1);

namespace App\Import;

use App\Database;
use App\Security\AuditLog;
use App\Security\Masker;

final class LotteryImporter
{
    /**
     * A chave do candidato é (ano letivo, número de inscrição). Reimportar o mesmo arquivo não duplica:
     * atualiza classificação, lista e nome se mudaram, e preserva a situação (convocado, matriculado…) já registrada.
     * @param array{candidatos:list<array<string,mixed>>,secoes:list<array<string,mixed>>,avisos:list<string>} $parsed
     * @return array{run_id:int}
     */
    public function save(array $parsed, int $year, bool $includeUnclassified, int $actorId, ?string $fileName, ?string $fileSha256): array
    {
        $run = ImportRun::start('SORTEIO_PDF', true, null, $year, $actorId, $fileName, $fileSha256);
        Database::setActor($actorId, 'CARGA_INICIAL_PLANILHA');
        try {
            \App\models\ClassRepository::ensureYear($year, $actorId);
            foreach ($parsed['avisos'] as $a) {
                $run->finding(ImportRun::AVISO, 'ARQUIVO_SORTEIO', $a);
            }
            foreach ($parsed['candidatos'] as $c) {
                $run->count('lidas');
                if (!empty($c['duplicate'])) { $run->count('ignoradas'); continue; }
                if ($c['classification'] === null && !$includeUnclassified) { $run->count('sem_classificacao_ignoradas'); continue; }
                $cur = Database::row('SELECT * FROM admission_candidates WHERE school_year = :y AND inscription_number = :i', ['y' => $year, 'i' => (int) $c['inscription']]);
                $row = ['language' => $c['language'], 'grade' => (int) $c['grade'], 'period' => $c['period'], 'classification' => $c['classification'],
                        'full_name' => mb_substr((string) $c['name'], 0, 160), 'full_name_norm' => mb_substr((string) $c['name_norm'], 0, 160), 'list_status' => $c['list_status'], 'sync_run_id' => $run->id];
                if ($cur === null) {
                    Database::insert('admission_candidates', $row + ['school_year' => $year, 'inscription_number' => (int) $c['inscription'], 'created_by' => $actorId]);
                    $run->count('criadas');
                    continue;
                }
                $changes = [];
                foreach (['language', 'grade', 'period', 'classification', 'full_name', 'full_name_norm', 'list_status'] as $k) {
                    if ((string) ($cur[$k] ?? '') !== (string) ($row[$k] ?? '')) { $changes[$k] = $row[$k]; }
                }
                if ($cur['deleted_at'] !== null) {
                    $run->finding(ImportRun::AVISO, 'CANDIDATO_NA_LIXEIRA', 'Inscrição ' . $c['inscription'] . ' (' . Masker::name((string) $c['name']) . ') está na lixeira; não foi alterada.');
                    $run->count('ignoradas');
                } elseif ($changes === []) {
                    $run->count('inalteradas');
                } else {
                    if (isset($changes['full_name_norm'])) {
                        $run->finding(ImportRun::AVISO, 'NOME_ALTERADO', 'Inscrição ' . $c['inscription'] . ': o nome no arquivo mudou em relação à importação anterior.');
                    }
                    Database::updateVersioned('admission_candidates', (int) $cur['id'], (int) $cur['version'], $changes + ['sync_run_id' => $run->id, 'updated_by' => $actorId]);
                    $run->count('atualizadas');
                }
            }
            $run->finish('OK', ['ano_letivo' => $year, 'secoes' => array_map(static fn(array $s): array => ['ano' => $s['grade'], 'periodo' => $s['period'],
                'classificados' => $s['classificados'], 'reserva' => $s['reserva'], 'sem_classificacao' => $s['sem_classificacao']], $parsed['secoes']),
                'incluir_sem_classificacao' => $includeUnclassified]);
            AuditLog::log('CRIAR', 'admission_candidates', null, "Importou o sorteio da SEEDUC para {$year}: " . ($run->counts['criadas'] ?? 0) . ' candidatos novos, ' . ($run->counts['atualizadas'] ?? 0) . ' atualizados');
        } finally {
            Database::setActor($actorId, 'APP');
        }
        return ['run_id' => $run->id];
    }
}
