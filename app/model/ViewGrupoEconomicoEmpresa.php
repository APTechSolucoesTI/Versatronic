<?php

class ViewGrupoEconomicoEmpresa extends TRecord
{
    const TABLENAME = 'view_grupo_economico_empresa';
    const PRIMARYKEY = 'id';

    public function __construct($id = null, $callObjectLoad = true)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('razao_social');
        parent::addAttribute('deleted_at');
        parent::addAttribute('documento_busca');
        parent::addAttribute('documento_formatado');
        parent::addAttribute('rotulo');
    }

    public function get_rotulo_seletor(): string
    {
        // O TDBMultiSearch renderiza HTML e usa :: para separar o ID do rótulo.
        $texto = htmlspecialchars((string) $this->rotulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace('::', '&#58;&#58;', $texto);
    }
}
