<?php
// app/controllers/CandidatesController.php — candidatos do sorteio da SEEDUC: consulta e registro da situação
declare(strict_types=1);

namespace App\controllers;

use App\Auth\Rbac;
use App\Database;
use App\Http\AuthenticatedController;
use App\Http\HttpException;
use App\Http\Request;
use App\Security\AuditLog;
use App\Security\SecureSession;
use App\Security\Validator;

final class CandidatesController extends AuthenticatedController
{
    public const OUTCOMES = ['PENDENTE' => 'Pendente', 'CONVOCADO' => 'Convocado', 'MATRICULADO' => 'Matriculado', 'DESISTIU' => 'Desistiu', 'NAO_COMPARECEU' => 'Não compareceu'];

    public function __construct(Request $request)
    {
        parent::__construct($request);
        Rbac::require('candidato.ver');
    }

    public function index(): never
    {
        $years = array_map('intval', array_column(Database::rows('SELECT DISTINCT school_year FROM admission_candidates WHERE deleted_at IS NULL ORDER BY school_year DESC'), 'school_year'));
        $f = ['ano' => (int) ($this->request->query('ano') ?: ($years[0] ?? date('Y'))), 'serie' => $this->request->query('serie', ''), 'periodo' => $this->request->query('periodo', ''),
              'lista' => $this->request->query('lista', ''), 'situacao' => $this->request->query('situacao', ''), 'q' => $this->request->query('q', '')];
        $where = ['c.deleted_at IS NULL', 'c.school_year = :y'];
        $p = ['y' => $f['ano']];
        if (ctype_digit((string) $f['serie']) && $f['serie'] !== '') { $where[] = 'c.grade = :g'; $p['g'] = (int) $f['serie']; }
        if (in_array($f['periodo'], ['MANHA', 'TARDE', 'NOITE'], true)) { $where[] = 'c.period = :pe'; $p['pe'] = $f['periodo']; }
        if (in_array($f['lista'], ['CLASSIFICADO', 'RESERVA'], true)) { $where[] = 'c.list_status = :l'; $p['l'] = $f['lista']; }
        if (isset(self::OUTCOMES[$f['situacao']])) { $where[] = 'c.outcome = :o'; $p['o'] = $f['situacao']; }
        if ($f['q'] !== '') {
            if (ctype_digit((string) $f['q'])) { $where[] = 'c.inscription_number = :qi'; $p['qi'] = (int) $f['q']; }
            else { $where[] = 'c.full_name_norm LIKE :q'; $p['q'] = '%' . str_replace(['%', '_'], ['\%', '\_'], Validator::normalizeName((string) $f['q'])) . '%'; }
        }
        $w = implode(' AND ', $where);
        $page = max(1, (int) ($this->request->query('pagina', '1') ?? 1));
        $per = 50;
        $total = (int) Database::value("SELECT COUNT(*) FROM admission_candidates c WHERE {$w}", $p);
        $rows = Database::rows("SELECT c.* FROM admission_candidates c WHERE {$w}
                                ORDER BY c.grade, c.period, (c.list_status = 'RESERVA'), (c.classification IS NULL), c.classification, c.inscription_number LIMIT {$per} OFFSET " . (($page - 1) * $per), $p);
        AuditLog::log('VER', 'admission_candidates', null, "Consultou candidatos do sorteio {$f['ano']} ({$total} no filtro)");
        $this->render('candidatos/lista', ['titulo' => 'Candidatos do sorteio', 'filtros' => $f, 'anos' => $years, 'linhas' => $rows, 'total' => $total, 'pagina' => $page, 'porPagina' => $per,
            'situacoes' => self::OUTCOMES, 'podeEditar' => $this->can('candidato.editar'),
            'resumo' => Database::rows("SELECT grade, period, SUM(list_status = 'CLASSIFICADO') AS classificados, SUM(list_status = 'RESERVA') AS reserva, SUM(outcome = 'MATRICULADO') AS matriculados,
                                               SUM(outcome = 'CONVOCADO') AS convocados FROM admission_candidates WHERE deleted_at IS NULL AND school_year = :y GROUP BY grade, period ORDER BY grade, period", ['y' => $f['ano']])]);
    }

    /** POST /candidatos/{id}/situacao */
    public function setOutcome(string $id): never
    {
        Rbac::require('candidato.editar');
        $c = Database::row('SELECT * FROM admission_candidates WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $id]) ?? throw HttpException::notFound();
        $new = (string) $this->request->input('outcome');
        if (!isset(self::OUTCOMES[$new])) {
            throw new HttpException(422, 'Situação inválida', 'Escolha uma situação da lista.');
        }
        if ($new !== $c['outcome']) {
            $ok = Database::updateVersioned('admission_candidates', (int) $c['id'], (int) $c['version'], ['outcome' => $new, 'outcome_at' => date('Y-m-d H:i:s.v'), 'outcome_by' => (int) $this->user['id'],
                'notes' => mb_substr((string) $this->request->input('notes', (string) $c['notes']), 0, 500) ?: null, 'updated_by' => (int) $this->user['id']]);
            if (!$ok) {
                throw new HttpException(409, 'Conflito', 'Este candidato foi alterado por outra pessoa. Recarregue a página.');
            }
            AuditLog::log('EDITAR', 'admission_candidates', (int) $c['id'], "Candidato inscrição {$c['inscription_number']}: situação {$c['outcome']} → {$new}", ['situacao' => ['de' => $c['outcome'], 'para' => $new]]);
        }
        SecureSession::flash('success', 'Situação registrada.');
        $back = (string) $this->request->input('voltar', '/candidatos');
        $this->redirect(str_starts_with($back, '/candidatos') ? $back : '/candidatos');
    }
}
