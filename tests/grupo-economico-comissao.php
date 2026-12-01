<?php
/**
 * Integration suite; NEVER run against an application database.
 * Start the disposable fixture (no volume, separate from the UI QA server):
 * docker run --rm -d --name versa-grupo-comissao-test --tmpfs /var/lib/postgresql/data
 *   -e POSTGRES_DB=versa_grupo_test -e POSTGRES_PASSWORD=local-grupo-fixture
 *   -p 127.0.0.1:15443:5432 postgres:16.3 -c versa.test_context=grupo_comissao
 * Run: php -d extension=pdo_pgsql -d extension=mbstring tests/grupo-economico-comissao.php
 * Stop: docker stop versa-grupo-comissao-test
 * The fixture's public schema is recreated on every run, only after both safety checks.
 * TOTVS is represented by a local PDO adapter: its SQL Server query is not validated here.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'init.php';

const GRUPO_FIXTURE_DSN = 'pgsql:host=127.0.0.1;port=15443;dbname=versa_grupo_test';
const GRUPO_FIXTURE_PASSWORD = 'local-grupo-fixture';
$db = new PDO(GRUPO_FIXTURE_DSN, 'postgres', GRUPO_FIXTURE_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($db->query('SELECT current_database()')->fetchColumn() !== 'versa_grupo_test'
    || $db->query("SELECT current_setting('versa.test_context', true)")->fetchColumn() !== 'grupo_comissao') {
    throw new RuntimeException('Refusing to change a database without the isolated group fixture marker.');
}
$info = ['type'=>'pgsql','host'=>'127.0.0.1','port'=>'15443','name'=>'versa_grupo_test',
    'user'=>'postgres','pass'=>GRUPO_FIXTURE_PASSWORD,'prep'=>'1'];
foreach (['minicrm','permission','log','corporerm'] as $name) {
    TConnection::setDatabaseInfo($name, $info);
}

function grupoCheck(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "OK: $message\n";
}

function grupoTransaction(callable $operation)
{
    TTransaction::open('minicrm');
    try {
        $result = $operation();
        TTransaction::close();
        return $result;
    } catch (Throwable $e) {
        TTransaction::rollbackAll();
        throw $e;
    }
}

function grupoReject(callable $operation, string $message, ?string $sqlState = null): void
{
    $rejected = false;
    try { $operation(); }
    catch (Throwable $e) {
        $rejected = $sqlState === null ? $e instanceof DomainException : $e instanceof PDOException && $e->getCode() === $sqlState;
        if (!$rejected) { throw $e; }
    }
    grupoCheck($rejected, $message);
}

function grupoResolve(PDO $db, ?int $pessoa, string $data, bool $aplicar = true): array
{
    $query = $db->prepare('SELECT * FROM public.resolver_comissao_cliente(CAST(? AS integer), CAST(? AS date), CAST(? AS boolean))');
    $query->execute([$pessoa, $data, $aplicar ? 'true' : 'false']);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    grupoCheck(count($rows) === 1, 'Resolver retorna exatamente uma decisão para cliente ' . ($pessoa ?? 'ausente'));
    foreach (['comissao_grupo','ativacao_grupo'] as $field) {
        if ($rows[0][$field] !== null) { $rows[0][$field] = json_decode($rows[0][$field], true, 512, JSON_THROW_ON_ERROR); }
    }
    return $rows[0];
}

/** Keeps the production service intact; replaces only its external SQL Server boundary. */
class GrupoTotvsFixture extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (!str_contains($query, 'TMOVRATCCU')) {
            throw new RuntimeException('Unexpected SQL at the isolated TOTVS boundary.');
        }
        return parent::prepare('SELECT codcoligada, numeromov, codcusto, valor FROM fixture_totvs_rateio
            WHERE data_emissao >= CAST(:data_inicial AS date) AND data_emissao <= CAST(:data_final AS date)', $options);
    }
}

try {
    $db->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public; SET jit=off');
    $base = file_get_contents('app/database/minicrm-pgsql.sql');
    // Use the actual table/view definitions. The legacy export repeats FK names;
    // its unrelated ALTER TABLE/index section is deliberately outside this fixture.
    preg_match_all('/CREATE TABLE\s+[^;]+;/i', $base, $tables);
    grupoCheck(count($tables[0]) > 20, 'Carrega as definições reais das tabelas legadas');
    foreach ($tables[0] as $sql) { $db->exec($sql); }
    foreach (['view_classificacao','view_comissao_repres'] as $view) {
        if (!preg_match('/CREATE VIEW ' . $view . '\s+AS\s+[^;]+;/i', $base, $match)) {
            throw new RuntimeException('Source view missing: ' . $view);
        }
        $db->exec($match[0]);
    }
    $columnsBefore = $db->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema='public' AND table_name='view_comissao_repres' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
    $db->exec(file_get_contents('app/database/migrations/20261201_001_grupo_economico.sql'));
    $columnsAfter = $db->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema='public' AND table_name='view_comissao_repres' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
    grupoCheck(array_slice($columnsAfter, 0, count($columnsBefore)) === $columnsBefore
        && end($columnsAfter)['column_name'] === 'comissao_grupo', 'Migration preserva ordem e tipos das colunas da view financeira');

    $today = $db->query('SELECT CURRENT_DATE::text')->fetchColumn();
    $db->exec("INSERT INTO categoria_cliente (id,codigo,nome) VALUES (6,'06','E');
        INSERT INTO regras_tipo_atividade (id,tipo,nome) VALUES (1,1,'Física'),(2,2,'Contato');
        INSERT INTO tipo_atividade (id,nome,regras_tipo_atividade_id) VALUES (1,'Visita',1),(2,'Contato',2);
        INSERT INTO prazo_atividade (categoria_cliente_id,regras_tipo_atividade_id,dias,ambos) VALUES (6,2,30,'N');
        INSERT INTO representante (id,codigo,razao_social) VALUES (1,'R1','Representante A'),(2,'R2','Representante B'),(3,'R3','Representante sem regra');
        INSERT INTO comissao_repres (representante_id,tipo_comissao,valor) VALUES (1,'P',10),(2,'V',25);
        INSERT INTO coligada (id,nome) VALUES (1,'Coligada fixture');
        INSERT INTO centro_custo (id,codcusto,nome) VALUES (1,'002.03.001','Serviços'),(2,'002.04.001','Outros serviços');");
    $names = [1=>'Matriz Alfa',2=>'Filial Alfa',3=>'Matriz Beta',4=>'Filial Beta',5=>'Direto elegível',6=>'Outra origem elegível',
        7=>'Faturado em conflito',8=>'Origem do representante A',9=>'Origem do representante B',10=>'Origem com prazo vencido',
        11=>'Filial sem prazo válido',12=>'Cliente individual ativo',13=>'Cliente individual inativo',14=>'Pessoa sem vínculo de cliente'];
    $insertPessoa = $db->prepare('INSERT INTO pessoa (id,codigo,tipo_pessoa_id,razao_social,nome_fantasia,cpf_cnpj,categoria_cliente_id,ativo) VALUES (?, ?, 1, ?, ?, ?, 6, \'S\')');
    $documentos = [1 => '12345678000190', 2 => '98.765.432/0001-10'];
    foreach ($names as $id => $nome) {
        $insertPessoa->execute([$id, 'C' . $id, $nome, $nome, $documentos[$id] ?? str_pad((string) $id, 14, '0', STR_PAD_LEFT)]);
        $rep = in_array($id, [6,9,12], true) ? 2 : ($id === 7 ? 3 : 1);
        $db->exec("INSERT INTO complemento (pessoa_id,representante_id,created_at) VALUES ($id,$rep,CURRENT_TIMESTAMP);
            INSERT INTO interacao (id,tipo_interacao_id,cliente_id,vendedor_id,etapa_interacao_id,data_inicio) VALUES ($id,1,$id,1,1,CURRENT_DATE)");
        if ($id !== 14) { $db->exec("INSERT INTO pessoa_grupo (pessoa_id,grupo_id) VALUES ($id,2)"); }
    }
    foreach ([1,4,5,6,8,9,12] as $id) {
        $db->exec("INSERT INTO interacao_atividade (interacao_id,tipo_atividade_id,estado_atividade_id,horario_final) VALUES ($id,2,2,CURRENT_DATE - INTERVAL '1 day')");
    }
    $db->exec("INSERT INTO interacao_atividade (interacao_id,tipo_atividade_id,estado_atividade_id,horario_final) VALUES (10,2,2,CURRENT_DATE - INTERVAL '30 days');
        INSERT INTO comissao_repres_excecao (pessoa_id,representante_id,tipo_comissao,valor,ativo) VALUES (1,1,'P',12,'S')");
    $db->beginTransaction();
    $alfa = (int) $db->query("INSERT INTO grupo_economico (nome,cliente_principal_id) VALUES ('Grupo Alfa',1) RETURNING id")->fetchColumn();
    $db->exec("INSERT INTO grupo_economico_cliente (grupo_id,pessoa_id) VALUES ($alfa,1),($alfa,2)");
    $db->commit();
    $db->exec(file_get_contents('app/database/migrations/20261201_003_grupo_economico_sem_principal.sql'));

    try {
        grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Representantes diferentes', [12,13]));
        throw new RuntimeException('Criação aceitou representantes diferentes.');
    } catch (DomainException $e) {
        foreach (['representante', 'Cliente individual ativo', 'Cliente individual inativo', 'Representante A', 'Representante B'] as $trecho) {
            grupoCheck(str_contains($e->getMessage(), $trecho), 'Aviso de representante inclui ' . $trecho);
        }
    }
    $db->exec("INSERT INTO categoria_cliente (id,codigo,nome) VALUES (5,'05','D'); UPDATE pessoa SET categoria_cliente_id=5 WHERE id=13");
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Duas divergências', [12,13])), 'Criação bloqueia divergência nos dois campos');
    $db->exec('UPDATE complemento SET representante_id=2 WHERE pessoa_id=13');
    $avisoCategoria = grupoTransaction(fn()=>GrupoEconomicoService::avisoDivergencias([12,13]));
    grupoCheck(str_contains($avisoCategoria, '00.000.000/0000-12 — Cliente individual ativo · Categoria E')
        && str_contains($avisoCategoria, '00.000.000/0000-13 — Cliente individual inativo · Categoria D')
        && !str_contains($avisoCategoria, 'Representante'), 'Aviso por categoria identifica os CNPJs, os valores e o campo divergente');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Categorias diferentes', [12,13])), 'Criação bloqueia categorias diferentes com representante igual');
    $db->exec('UPDATE pessoa SET categoria_cliente_id=NULL WHERE id=13');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Categoria ausente', [12,13])), 'Criação bloqueia categoria definida junto de categoria ausente');
    $db->exec('UPDATE pessoa SET categoria_cliente_id=6 WHERE id=13; UPDATE complemento SET representante_id=NULL WHERE pessoa_id=13');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Representante ausente', [12,13])), 'Criação bloqueia representante definido junto de representante ausente');
    $db->exec('UPDATE complemento SET representante_id=0 WHERE pessoa_id=12');
    grupoCheck(grupoTransaction(fn()=>GrupoEconomicoService::avisoDivergencias([12,13])) === null, 'Zero e nulo identificam empresas sem representante');
    $db->exec('UPDATE complemento SET representante_id=2 WHERE pessoa_id=12');
    $db->exec('UPDATE complemento SET representante_id=1 WHERE pessoa_id=13; UPDATE pessoa SET categoria_cliente_id=5 WHERE id=2');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar($alfa, 'Tentativa de edição', [1,2])), 'Edição bloqueia divergência que surgiu depois do cadastro');
    $alfaSemMudancas = grupoTransaction(fn()=>GrupoEconomicoService::obter($alfa));
    grupoCheck($alfaSemMudancas['nome'] === 'Grupo Alfa' && array_map('intval', $alfaSemMudancas['empresas']) === [1,2], 'Edição bloqueada preserva nome e vínculos');
    $db->exec('UPDATE pessoa SET categoria_cliente_id=6 WHERE id=2');

    $beta = grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Grupo Beta', [3,4,4]));
    $db->exec('UPDATE complemento SET representante_id=1 WHERE pessoa_id IN (6,7,9)');
    $diretoGrupo = grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Grupo Direto', [5,6]));
    $conflitoGrupo = grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Grupo Conflito', [7,8,9]));
    $db->exec('UPDATE complemento SET representante_id=2 WHERE pessoa_id IN (6,9); UPDATE complemento SET representante_id=3 WHERE pessoa_id=7');
    $vencidoGrupo = grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Grupo Vencido', [10,11]));
    $list = grupoTransaction(fn()=>GrupoEconomicoService::listar('filial alfa'));
    grupoCheck($list['total'] === 1 && (int) $list['items'][0]->id === $alfa, 'CRUD pesquisa por empresa vinculada, sem duplicar grupos');
    $loaded = grupoTransaction(fn()=>GrupoEconomicoService::obter($alfa));
    grupoCheck(array_map('intval', $loaded['empresas']) === [1,2] && !array_key_exists('cliente_principal_id', $loaded),
        'Migração mantém a antiga principal e os demais vínculos na mesma lista');
    foreach (['12.345.678/0001-90', '98765432000110'] as $cnpj) {
        $porCnpj = grupoTransaction(fn()=>GrupoEconomicoService::listar($cnpj));
        grupoCheck($porCnpj['total'] === 1 && (int) $porCnpj['items'][0]->id === $alfa, 'Listagem encontra CNPJ com ou sem máscara: ' . $cnpj);
    }
    $rotulos = $db->query('SELECT rotulo FROM view_grupo_economico_empresa WHERE id IN (1,2) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    grupoCheck($rotulos === ['12.345.678/0001-90 — Matriz Alfa', '98.765.432/0001-10 — Filial Alfa'], 'Seletor combina CNPJ formatado e razão social');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Grupo duplicado', [1,13])), 'Unicidade impede cliente em dois grupos', '23505');
    grupoCheck((int) $db->query('SELECT count(*) FROM grupo_economico')->fetchColumn() === 5, 'Falha de unicidade não deixa grupo parcial');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Vazio', [])), 'Grupo sem empresa é rejeitado');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Inválido', [0,13])), 'Empresa inválida é rejeitada');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Inválido', [14])), 'Pessoa que não é cliente não entra em grupo');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, ' ', [12])), 'Nome vazio é rejeitado');

    $filial = grupoResolve($db, 2, $today);
    grupoCheck($filial['cliente_ativo'] && (int) $filial['representante_id'] === 1
        && $filial['comissao_grupo']['modo'] === 'grupo' && $filial['comissao_grupo']['origem_pessoa_id'] === 1
        && (float) $filial['valor_comissao_regra'] === 12.0, 'Matriz ativa habilita filial e preserva exceção da origem');
    $db->exec("UPDATE interacao_atividade SET horario_final=CURRENT_DATE - INTERVAL '60 days' WHERE interacao_id=1;
        INSERT INTO interacao_atividade (interacao_id,tipo_atividade_id,estado_atividade_id,horario_final) VALUES (2,2,2,CURRENT_DATE - INTERVAL '1 day')");
    $matriz = grupoResolve($db, 1, $today);
    grupoCheck($matriz['comissao_grupo']['modo'] === 'grupo' && $matriz['comissao_grupo']['origem_pessoa_id'] === 2, 'Filial ativa também habilita a matriz');
    $db->exec("DELETE FROM interacao_atividade WHERE interacao_id=2; UPDATE interacao_atividade SET horario_final=CURRENT_DATE - INTERVAL '1 day' WHERE interacao_id=1");
    $direto = grupoResolve($db, 5, $today);
    grupoCheck((int) $direto['representante_id'] === 1 && $direto['comissao_grupo']['modo'] === 'individual'
        && count($direto['comissao_grupo']['candidatos']) === 2, 'Representante direto elegível tem prioridade sobre outro representante do grupo');
    $conflito = grupoResolve($db, 7, $today);
    grupoCheck($conflito['representante_id'] === null && $conflito['comissao_grupo']['modo'] === 'conflito'
        && count($conflito['comissao_grupo']['candidatos']) === 2, 'Dois representantes sem elegibilidade direta exigem decisão da Gerência');
    $individual = grupoResolve($db, 12, $today);
    grupoCheck($individual['cliente_ativo'] && (int) $individual['representante_id'] === 2 && $individual['comissao_grupo'] === null,
        'Cliente sem grupo mantém comportamento individual');
    $semGrupo = grupoResolve($db, 13, $today);
    grupoCheck(!$semGrupo['cliente_ativo'] && $semGrupo['ativacao_grupo'] === null, 'Inativo sem grupo não herda atividades de outro cliente');
    $semAplicar = grupoResolve($db, 2, $today, false);
    grupoCheck(!$semAplicar['cliente_ativo'] && $semAplicar['comissao_grupo'] === null, 'Flag desabilitada preserva fluxo sem grupo');
    $expirado = grupoResolve($db, 11, $today);
    grupoCheck(!$expirado['cliente_ativo'] && $expirado['comissao_grupo']['modo'] === 'inelegivel'
        && $expirado['ativacao_grupo'] === null, 'Prazo vencido exato não habilita outra empresa');
    $ausente = grupoResolve($db, null, $today);
    grupoCheck(!$ausente['cliente_ativo'] && $ausente['representante_id'] === null, 'Cliente não localizado resulta em decisão vazia segura');

    $classification = $db->query("SELECT id,dentro_prazo_ambos,ativacao_grupo FROM view_classificacao_grupo WHERE id IN (2,11,12,13) ORDER BY id")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    grupoCheck($classification[2]['dentro_prazo_ambos'] === 'Sim' && $classification[2]['ativacao_grupo'] !== null
        && $classification[11]['dentro_prazo_ambos'] === 'Não' && $classification[12]['dentro_prazo_ambos'] === 'Sim'
        && $classification[13]['dentro_prazo_ambos'] === 'Não', 'Wrapper de classificação ativa pelo grupo e conserva estados individuais');

    $insertNota = $db->prepare('INSERT INTO nota_baixada (id,coligada_id,nota_status_id,numero,documento,valor_total,data_emissao,data_emissao_os,tem_comissao,comissao,comissao_grupo) VALUES (?,1,1,?,?,1000,CURRENT_DATE,CURRENT_DATE - INTERVAL \'2 days\',?,?,CAST(? AS jsonb))');
    $cnpjFilial = preg_replace('/[^0-9]/', '', $documentos[2]);
    $insertNota->execute([101,'000101',$cnpjFilial,'S',120,json_encode($filial['comissao_grupo'], JSON_THROW_ON_ERROR)]);
    $insertNota->execute([102,'000102',str_pad('7',14,'0',STR_PAD_LEFT),'G',0,json_encode($conflito['comissao_grupo'], JSON_THROW_ON_ERROR)]);
    $insertNota->execute([103,'000103',str_pad('12',14,'0',STR_PAD_LEFT),'S',25,null]);
    $insertNota->execute([104,'000104',$cnpjFilial,null,0,null]);
    $insertNota->execute([105,'000105',str_pad('7',14,'0',STR_PAD_LEFT),null,0,null]);
    $insertNota->execute([106,'000106',str_pad('5',14,'0',STR_PAD_LEFT),null,0,null]);
    $db->exec('CREATE TABLE fixture_totvs_rateio (codcoligada integer,numeromov text,codcusto text,valor numeric,data_emissao date)');
    foreach ([101,102,103,104,105,106] as $id) {
        $db->exec("INSERT INTO fixture_totvs_rateio VALUES (1,'000$id','002.03.001',600,CURRENT_DATE),(1,'000$id','002.04.001',400,CURRENT_DATE)");
    }
    // Install only the external connection in Adianti's keep-alive cache.
    $totvsInfo = $info + ['keep'=>1];
    TConnection::setDatabaseInfo('corporerm', $totvsInfo);
    $external = new GrupoTotvsFixture(GRUPO_FIXTURE_DSN, 'postgres', GRUPO_FIXTURE_PASSWORD, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pool = new ReflectionProperty(TConnection::class, 'keep_connections');
    $cached = $pool->getValue() ?? [];
    $cached[md5(serialize($totvsInfo))] = $external;
    $pool->setValue(null, $cached);
    $automatico = SigissWebService::atualizarComissaoNotasBaixadasPorPeriodo($today, $today, false, 104);
    if (($automatico['status'] ?? '') !== 'success') {
        throw new RuntimeException('Falha no serviço automático: ' . ($automatico['mensagem'] ?? 'resposta vazia'));
    }
    grupoCheck(true, 'Serviço automático executa cálculo e rateio transacionais');
    $notaAuto = $db->query('SELECT tem_comissao,comissao,comissao_grupo FROM nota_baixada WHERE id=104')->fetch(PDO::FETCH_ASSOC);
    grupoCheck($notaAuto['tem_comissao'] === 'S' && (float) $notaAuto['comissao'] === 120.0 && $notaAuto['comissao_grupo'] !== null,
        'Serviço automático grava valor e snapshot da origem em grupo');
    grupoCheck((float) $db->query('SELECT sum(comissao_centro_custo) FROM centro_custo_nota WHERE nota_baixada_id=104')->fetchColumn() === 120.0,
        'Rateio de dois centros de custo soma a comissão sem duplicar');
    $automaticConflict = SigissWebService::atualizarComissaoNotasBaixadasPorPeriodo($today, $today, false, 105);
    $pending = $db->query('SELECT tem_comissao,comissao,comissao_grupo FROM nota_baixada WHERE id=105')->fetch(PDO::FETCH_ASSOC);
    grupoCheck($automaticConflict['status'] === 'success' && $pending['tem_comissao'] === 'G' && (float) $pending['comissao'] === 0.0
        && json_decode($pending['comissao_grupo'], true)['modo'] === 'conflito'
        && (int) $db->query('SELECT count(*) FROM centro_custo_nota WHERE nota_baixada_id=105')->fetchColumn() === 0,
        'Serviço grava G com candidatos persistidos e não gera rateio para conflito');
    $automaticDirect = SigissWebService::atualizarComissaoNotasBaixadasPorPeriodo($today, $today, false, 106);
    $directPaid = $db->query('SELECT tem_comissao,comissao,comissao_grupo FROM nota_baixada WHERE id=106')->fetch(PDO::FETCH_ASSOC);
    grupoCheck($automaticDirect['status'] === 'success' && $directPaid['tem_comissao'] === 'S' && (float) $directPaid['comissao'] === 100.0
        && json_decode($directPaid['comissao_grupo'], true)['modo'] === 'individual',
        'Serviço remunera representante direto elegível sem substituir pela regra do grupo');

    grupoTransaction(fn()=>GrupoEconomicoService::salvar($alfa, 'Grupo Alfa renomeado', [2]));
    $alfaEditado = grupoTransaction(fn()=>GrupoEconomicoService::obter($alfa));
    grupoCheck(array_map('intval', $alfaEditado['empresas']) === [2], 'Edição permite remover a antiga empresa principal');
    $db->exec("UPDATE representante SET razao_social='Representante alterado ' || id; UPDATE complemento SET representante_id=3 WHERE pessoa_id=2");
    $viewSaved = $db->query('SELECT representante,comissao_grupo FROM view_comissao_repres WHERE id=101')->fetch(PDO::FETCH_ASSOC);
    grupoCheck($viewSaved['representante'] === 'Representante A' && json_decode($viewSaved['comissao_grupo'], true)['grupo_nome'] === 'Grupo Alfa',
        'View preserva representante e nome do grupo salvos após renomear os cadastros');
    grupoTransaction(fn()=>GrupoEconomicoService::arquivar($alfa));
    grupoCheck((int) $db->query("SELECT count(*) FROM grupo_economico_cliente WHERE grupo_id=$alfa")->fetchColumn() === 0
        && $db->query('SELECT comissao_grupo FROM nota_baixada WHERE id=104')->fetchColumn() === $notaAuto['comissao_grupo'],
        'Arquivamento libera vínculos sem modificar snapshots anteriores');
    $repetido = SigissWebService::atualizarComissaoNotasBaixadasPorPeriodo($today, $today, false, 104);
    grupoCheck($repetido['status'] === 'success' && $db->query('SELECT comissao_grupo FROM nota_baixada WHERE id=104')->fetchColumn() === $notaAuto['comissao_grupo']
        && (float) $db->query('SELECT sum(comissao_centro_custo) FROM centro_custo_nota WHERE nota_baixada_id=104')->fetchColumn() === 120.0,
        'Reprocessamento não troca atribuição nem recria rateio de grupo já fechado');
    grupoReject(fn()=>grupoTransaction(fn()=>GrupoEconomicoService::obter($alfa)), 'Grupo arquivado não retorna no editor');
    $db->exec('UPDATE complemento SET representante_id=1 WHERE pessoa_id=2');
    grupoTransaction(fn()=>GrupoEconomicoService::salvar(null, 'Novo grupo permitido', [1,2]));
    grupoCheck(true, 'Empresas de grupo arquivado podem entrar em novo grupo');

    grupoTransaction(fn()=>GrupoEconomicoService::arquivar($conflitoGrupo));
    $invalido = SigissWebService::confirmarComissaoManualNota(102, 999, 'Escolha inválida de representante', 99);
    grupoCheck($invalido['status'] === 'error' && $db->query('SELECT tem_comissao FROM nota_baixada WHERE id=102')->fetchColumn() === 'G',
        'Resolução rejeita representante fora dos candidatos persistidos e preserva G');
    $resolvido = SigissWebService::confirmarComissaoManualNota(102, 2, 'Decisão gerencial registrada na fixture', 99);
    grupoCheck($resolvido['status'] === 'success', 'Gerência resolve a partir do snapshot mesmo após arquivar o grupo');
    $resolucao = $db->query('SELECT tem_comissao,comissao,comissao_grupo FROM nota_baixada WHERE id=102')->fetch(PDO::FETCH_ASSOC);
    $resolvedSnapshot = json_decode($resolucao['comissao_grupo'], true, 512, JSON_THROW_ON_ERROR);
    grupoCheck($resolucao['tem_comissao'] === 'S' && (float) $resolucao['comissao'] === 25.0
        && $resolvedSnapshot['representante_nome'] === 'Representante B' && $resolvedSnapshot['resolvido_por'] === 99,
        'Resolução preserva nome e regra fixa registrados, sem consultar representante atual');
    grupoCheck((int) $db->query('SELECT count(*) FROM controle_nota WHERE nota_baixada_id=102 AND created_by=99')->fetchColumn() === 1,
        'Resolução registra justificativa e usuário uma única vez');
    $replay = SigissWebService::confirmarComissaoManualNota(102, 2, 'Tentativa duplicada da decisão', 99);
    grupoCheck($replay['status'] === 'error' && (int) $db->query('SELECT count(*) FROM controle_nota WHERE nota_baixada_id=102')->fetchColumn() === 1,
        'Repetição da resolução não duplica autorização');
    $viewRows = $db->query('SELECT id,representante FROM view_comissao_repres ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $rows = array_column($viewRows, 'representante', 'id');
    grupoCheck(count($viewRows) === 6 && count($rows) === 6 && $rows[101] === 'Representante A' && $rows[102] === 'Representante B'
        && $rows[103] === 'Representante alterado 2' && $rows[105] === null,
        'View conserva uma linha por nota, snapshots, conflito sem representante e fallback legado');
    echo "Grupo econômico: migration, SQL, classificação, CRUD, cálculo e resolução validados.\n";
} finally {
    TTransaction::rollbackAll();
}
