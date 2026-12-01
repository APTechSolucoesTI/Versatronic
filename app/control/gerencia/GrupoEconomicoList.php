<?php

class GrupoEconomicoList extends TPage
{
    private $grid;
    private $navigation;
    private $loaded = false;
    private const FORM = 'form_grupo_economico';
    private const TOKEN = 'grupo_economico_form_token';

    public function __construct($param = null)
    {
        parent::__construct();
        self::autorizar();
        if (!empty($param['target_container'])) {
            $this->adianti_target_container = $param['target_container'];
        }
        $search = new BootstrapFormBuilder('form_busca_grupo_economico');
        $search->setFormTitle('Grupos econômicos');
        $busca = new TEntry('busca');
        $busca->setSize('100%');
        $busca->setMaxLength(150);
        $labelBusca = new TLabel('Buscar por grupo, razão social ou CNPJ');
        $labelBusca->setProperty('for', $busca->getId());
        $search->addFields([$labelBusca, $busca]);
        $search->addAction('Buscar', new TAction([$this, 'onSearch']), 'fas:search');
        $search->addAction('Novo grupo', new TAction([self::class, 'onEdit'], ['static' => 1]), 'fas:plus');
        $search->setData((object) ['busca' => TSession::getValue('grupo_economico_busca') ?? '']);

        $this->grid = new BootstrapDatagridWrapper(new TDataGrid());
        $this->grid->style = 'width:100%';
        foreach (['nome' => 'Grupo', 'empresas' => 'Empresas vinculadas'] as $field => $label) {
            $column = new TDataGridColumn($field, $label, $field === 'empresas' ? 'right' : 'left');
            if ($field !== 'empresas') {
                $column->setTransformer(function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); });
            }
            $this->grid->addColumn($column);
        }
        foreach (['onView' => ['Consultar', 'far:eye'], 'onEdit' => ['Editar', 'far:edit'], 'onConfirmArchive' => ['Arquivar', 'fas:archive']] as $method => $details) {
            $action = new TDataGridAction([self::class, $method]);
            $action->setField('id');
            $action->setLabel($details[0]);
            $action->setImage($details[1]);
            $this->grid->addAction($action);
        }
        $this->grid->createModel();
        $this->navigation = new TPageNavigation();
        $this->navigation->setAction(new TAction([$this, 'onReload']));
        $this->navigation->enableCounters();
        $panel = new TPanelGroup('Grupos cadastrados');
        $panel->getBody()->class .= ' table-responsive';
        $panel->add($this->grid);
        $panel->addFooter($this->navigation);
        $container = new TVBox();
        $container->style = 'width:100%';
        $container->add($search);
        $container->add($panel);
        parent::add($container);
    }

    private static function autorizar(?string $method = null): void
    {
        $actions = TSession::getValue('programs_actions');
        if (!TSession::getValue('logged') || !SystemPermission::checkPermission(self::class) || ($method !== null && isset($actions[self::class][$method]) && $actions[self::class][$method] == false)) {
            throw new RuntimeException('Você não tem permissão para acessar grupos econômicos.');
        }
    }

    public function onSearch($param): void
    {
        self::autorizar();
        $busca = $param['busca'] ?? '';
        TSession::setValue('grupo_economico_busca', is_string($busca) ? mb_substr(trim($busca), 0, 150) : '');
        $this->onReload(['offset' => 0, 'first_page' => 1]);
    }

    public function onReload($param = null): void
    {
        self::autorizar();
        try {
            $offset = filter_var($param['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483600]]);
            $offset = $offset === false ? 0 : $offset;
            TTransaction::open('minicrm');
            $data = GrupoEconomicoService::listar((string) (TSession::getValue('grupo_economico_busca') ?? ''), $offset);
            TTransaction::close();
            $this->grid->clear();
            foreach ($data['items'] as $item) {
                $this->grid->addItem($item);
            }
            $this->navigation->setCount($data['total']);
            $this->navigation->setLimit(20);
            $this->navigation->setProperties(array_merge((array) $param, ['offset' => $data['offset']]));
            $this->loaded = true;
        } catch (Throwable $e) {
            TTransaction::rollback();
            error_log('Falha ao listar grupos econômicos: ' . get_class($e));
            new TMessage('error', 'Não foi possível carregar os grupos. Tente novamente.');
        }
    }

    public function show()
    {
        if (!$this->loaded) {
            $this->onReload(func_num_args() ? func_get_arg(0) : []);
        }
        parent::show();
    }

    public static function onView($param): void
    {
        self::autorizar('onView');
        self::formulario($param, true);
    }

    public static function onEdit($param): void
    {
        self::autorizar('onEdit');
        self::formulario($param, false);
    }

    private static function formulario($param, bool $somenteLeitura): void
    {
        self::autorizar();
        try {
            $dados = ['id' => '', 'nome' => '', 'empresas' => []];
            $aviso = null;
            if (!empty($param['key'])) {
                TTransaction::open('minicrm');
                $dados = GrupoEconomicoService::obter(GrupoEconomicoService::id($param['key']));
                $aviso = GrupoEconomicoService::avisoDivergencias($dados['empresas']);
                TTransaction::close();
            } elseif ($somenteLeitura) {
                throw new DomainException('Grupo não encontrado.');
            }
            $window = TWindow::create($somenteLeitura ? 'Consultar grupo econômico' : 'Grupo econômico', 0.65, null);
            $window->setMinWidth(0.95, 600);
            $window->removePadding();
            $form = new BootstrapFormBuilder(self::FORM);
            $token = bin2hex(random_bytes(32));
            TSession::setValue(self::TOKEN, ['token' => $token, 'id' => (string) $dados['id'], 'window' => $window->getId(), 'purpose' => 'save']);
            $id = new THidden('id');
            $csrf = new THidden('grupo_token');
            $csrf->setValue($token);
            $nome = new TEntry('nome');
            $nome->setMaxLength(150);
            $criteria = new TCriteria();
            $criteria->add(new TFilter('deleted_at', 'is', null));
            $criteria->add(new TFilter('id', 'in', '(SELECT pessoa_id FROM pessoa_grupo WHERE grupo_id = ' . (int) Grupo::CLIENTE . ')'));
            $empresas = new TDBMultiSearch('empresas', 'minicrm', 'ViewGrupoEconomicoEmpresa', 'id', 'razao_social', 'razao_social asc', $criteria);
            $empresas->disableIdSearch();
            $empresas->setFilterColumns(['razao_social', 'documento_busca', 'documento_formatado']);
            $empresas->setMinLength(2);
            $empresas->setMask('{rotulo_seletor}');
            $empresas->setProperty('placeholder', 'Digite o CNPJ ou a razão social');
            $nome->setProperty('aria-required', 'true');
            $empresas->setProperty('aria-required', 'true');
            foreach ([$nome, $empresas] as $field) {
                $field->setSize('100%');
                if ($somenteLeitura) { $field->setEditable(false); }
            }
            $form->addFields([$id, $csrf]);
            if ($aviso !== null) {
                $alerta = new TElement('div');
                $alerta->class = 'alert alert-warning';
                $alerta->role = 'status';
                $alerta->add(self::formatarAviso($aviso));
                $form->addContent([$alerta]);
            }
            foreach (['Nome do grupo' => $nome, 'Empresas vinculadas' => $empresas] as $texto => $field) {
                $label = new TLabel($texto);
                $label->setProperty('for', $field->getId());
                $form->addFields([$label, $field]);
            }
            if (!$somenteLeitura) {
                $form->addAction('Salvar', new TAction([self::class, 'onSave'], ['static' => 1]), 'fas:save')->addStyleClass('btn-primary');
            }
            $form->setData((object) $dados);
            $window->add($form);
            $window->show();
        } catch (DomainException $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        } catch (Throwable $e) {
            TTransaction::rollback();
            error_log('Falha ao abrir grupo econômico: ' . get_class($e));
            new TMessage('error', 'Não foi possível abrir o grupo. Tente novamente.');
        }
    }

    private static function formatarAviso(string $aviso): string
    {
        $texto = str_replace("\n", '</p><p>', htmlspecialchars($aviso, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        return '<div style="max-height:40vh;overflow:auto"><p>' . $texto . '</p></div>';
    }

    private static function validarPost(string $purpose): array
    {
        self::autorizar();
        $state = TSession::getValue(self::TOKEN);
        $token = $_POST['grupo_token'] ?? null;
        $id = $_POST['id'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_array($state) || ($state['purpose'] ?? '') !== $purpose || !is_string($token) || !isset($state['token']) || !hash_equals($state['token'], $token) || !is_string($id) || !hash_equals((string) $state['id'], $id)) {
            throw new DomainException('A sessão do formulário expirou. Abra-o novamente.');
        }
        return $state;
    }

    public static function onSave($param): void
    {
        try {
            $state = self::validarPost('save');
            TTransaction::open('minicrm');
            GrupoEconomicoService::salvar($_POST['id'] ?? '', $_POST['nome'] ?? null, $_POST['empresas'] ?? []);
            TTransaction::close();
            TSession::setValue(self::TOKEN, null);
            TWindow::closeWindow($state['window']);
            TToast::show('success', 'Grupo salvo com sucesso.', 'topRight', 'far:check-circle');
            TApplication::loadPage(self::class, 'onReload');
        } catch (DomainException $e) {
            TTransaction::rollback();
            new TMessage('error', self::formatarAviso($e->getMessage()));
        } catch (Throwable $e) {
            TTransaction::rollback();
            if ($e instanceof PDOException && $e->getCode() === '23505') {
                new TMessage('error', 'Uma das empresas já está vinculada a outro grupo.');
            } else {
                error_log('Falha ao salvar grupo econômico: ' . get_class($e));
                new TMessage('error', 'Não foi possível salvar o grupo. Tente novamente.');
            }
        }
    }

    public static function onConfirmArchive($param): void
    {
        self::autorizar();
        try {
            $id = GrupoEconomicoService::id($param['key'] ?? null);
            TTransaction::open('minicrm');
            $dados = GrupoEconomicoService::obter($id);
            TTransaction::close();
            $window = TWindow::create('Arquivar grupo econômico', 0.45, null);
            $form = new BootstrapFormBuilder('form_arquivar_grupo_economico');
            $token = bin2hex(random_bytes(32));
            TSession::setValue(self::TOKEN, ['token' => $token, 'id' => (string) $id, 'window' => $window->getId(), 'purpose' => 'archive']);
            $idField = new THidden('id');
            $tokenField = new THidden('grupo_token');
            $idField->setValue((string) $id);
            $tokenField->setValue($token);
            $form->addFields([$idField, $tokenField]);
            $form->addContent([new TLabel('Arquivar o grupo ' . htmlspecialchars($dados['nome'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '? As empresas serão desvinculadas.')]);
            $form->addAction('Confirmar arquivamento', new TAction([self::class, 'onArchive'], ['static' => 1]), 'fas:archive');
            $window->add($form);
            $window->show();
        } catch (DomainException $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        } catch (Throwable $e) {
            TTransaction::rollback();
            error_log('Falha ao abrir arquivamento de grupo: ' . get_class($e));
            new TMessage('error', 'Não foi possível abrir a confirmação. Tente novamente.');
        }
    }

    public static function onArchive($param): void
    {
        try {
            $state = self::validarPost('archive');
            TTransaction::open('minicrm');
            GrupoEconomicoService::arquivar(GrupoEconomicoService::id($_POST['id']));
            TTransaction::close();
            TSession::setValue(self::TOKEN, null);
            TWindow::closeWindow($state['window']);
            TToast::show('success', 'Grupo arquivado.', 'topRight', 'far:check-circle');
            TApplication::loadPage(self::class, 'onReload');
        } catch (DomainException $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        } catch (Throwable $e) {
            TTransaction::rollback();
            error_log('Falha ao arquivar grupo econômico: ' . get_class($e));
            new TMessage('error', 'Não foi possível arquivar o grupo. Tente novamente.');
        }
    }
}
