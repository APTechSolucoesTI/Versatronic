<?php

/** Operações transacionais do cadastro de grupos econômicos. */
class GrupoEconomicoService
{
    public static function id($value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($id === false) {
            throw new DomainException('Selecione um registro válido.');
        }
        return $id;
    }

    public static function listar(string $busca, int $offset = 0): array
    {
        $offset = max(0, min($offset, 2147483600));
        $db = TTransaction::get();
        $where = 'g.deleted_at IS NULL';
        $params = [];
        if ($busca !== '') {
            $where .= ' AND (g.nome ILIKE :busca OR EXISTS (
                SELECT 1 FROM public.grupo_economico_cliente m
                JOIN public.view_grupo_economico_empresa p ON p.id = m.pessoa_id
                WHERE m.grupo_id = g.id AND (p.razao_social ILIKE :empresa
                    OR p.documento_busca ILIKE :documento OR p.documento_formatado ILIKE :documento_formatado)
            ))';
            $termo = '%' . $busca . '%';
            $params = [':busca' => $termo, ':empresa' => $termo, ':documento' => $termo, ':documento_formatado' => $termo];
        }
        $count = $db->prepare("SELECT COUNT(*) FROM public.grupo_economico g WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        if ($total && $offset >= $total) {
            $offset = (int) (floor(($total - 1) / 20) * 20);
        }
        $query = $db->prepare("SELECT g.id, g.nome, (SELECT COUNT(*) FROM public.grupo_economico_cliente m WHERE m.grupo_id = g.id) AS empresas FROM public.grupo_economico g WHERE $where ORDER BY g.nome, g.id LIMIT 20 OFFSET $offset");
        $query->execute($params);
        return ['items' => $query->fetchAll(PDO::FETCH_OBJ), 'total' => $total, 'offset' => $offset];
    }

    public static function obter(int $id): array
    {
        $db = TTransaction::get();
        $query = $db->prepare('SELECT id, nome FROM public.grupo_economico WHERE id = ? AND deleted_at IS NULL');
        $query->execute([$id]);
        $grupo = $query->fetch(PDO::FETCH_ASSOC);
        if (!$grupo) {
            throw new DomainException('Grupo não encontrado ou já arquivado.');
        }
        $query = $db->prepare('SELECT pessoa_id FROM public.grupo_economico_cliente WHERE grupo_id = ? ORDER BY pessoa_id');
        $query->execute([$id]);
        $grupo['empresas'] = $query->fetchAll(PDO::FETCH_COLUMN);
        return $grupo;
    }

    /** Usa a categoria atual e o mesmo complemento usado na comissão. */
    public static function avisoDivergencias(array $ids, bool $bloquearComplementos = false): ?string
    {
        if (count($ids) < 2) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $lock = $bloquearComplementos ? 'FOR SHARE OF c' : '';
        $query = TTransaction::get()->prepare("SELECT v.rotulo, p.categoria_cliente_id, cc.nome AS categoria,
                NULLIF(comp.representante_id, 0) AS representante_id, r.razao_social AS representante, r.codigo AS codigo_representante
            FROM public.pessoa p
            JOIN public.view_grupo_economico_empresa v ON v.id = p.id
            LEFT JOIN public.categoria_cliente cc ON cc.id = p.categoria_cliente_id
            LEFT JOIN LATERAL (
                SELECT c.representante_id
                FROM public.complemento c
                WHERE c.pessoa_id = p.id AND c.deleted_at IS NULL AND c.representante_id IS NOT NULL
                ORDER BY c.created_at DESC NULLS LAST, c.id DESC
                LIMIT 1 $lock
            ) comp ON true
            LEFT JOIN public.representante r ON r.id = comp.representante_id
            WHERE p.id IN ($placeholders)
            ORDER BY p.id");
        $query->execute($ids);
        $empresas = $query->fetchAll(PDO::FETCH_ASSOC);
        $categoriasDiferentes = count(array_unique(array_column($empresas, 'categoria_cliente_id'))) > 1;
        $representantesDiferentes = count(array_unique(array_column($empresas, 'representante_id'))) > 1;
        if (!$categoriasDiferentes && !$representantesDiferentes) {
            return null;
        }

        $campos = $categoriasDiferentes && $representantesDiferentes ? 'categoria e representante'
            : ($categoriasDiferentes ? 'categoria' : 'representante');
        $linhas = ["O grupo tem divergência de $campos. Para salvar, corrija os cadastros ou ajuste as empresas vinculadas."];
        foreach ($empresas as $empresa) {
            $detalhes = [$empresa['rotulo']];
            if ($categoriasDiferentes) {
                $detalhes[] = $empresa['categoria_cliente_id'] === null ? 'Sem categoria'
                    : 'Categoria ' . ($empresa['categoria'] ?? '#' . $empresa['categoria_cliente_id']);
            }
            if ($representantesDiferentes) {
                $codigo = $empresa['codigo_representante'];
                $detalhes[] = $empresa['representante_id'] === null ? 'Sem representante'
                    : 'Representante ' . ($codigo !== null && $codigo !== '' ? $codigo . ' — ' : '')
                        . ($empresa['representante'] ?? '#' . $empresa['representante_id']);
            }
            $linhas[] = preg_replace('/[\r\n]+/', ' ', implode(' · ', $detalhes));
        }
        return implode("\n", $linhas);
    }

    /** Chamada dentro de uma transação do minicrm. */
    public static function salvar($id, $nome, $empresas): int
    {
        $id = $id === '' || $id === null ? null : self::id($id);
        if (!is_string($nome) || trim($nome) === '' || mb_strlen(trim($nome)) > 150) {
            throw new DomainException('Informe o nome do grupo com até 150 caracteres.');
        }
        if (!is_array($empresas) || !$empresas || count($empresas) > 1000) {
            throw new DomainException('Selecione de 1 a 1.000 empresas vinculadas.');
        }
        $ids = array_values(array_unique(array_map([self::class, 'id'], $empresas)));
        sort($ids, SORT_NUMERIC);
        $db = TTransaction::get();
        if ($id !== null) {
            $lock = $db->prepare('SELECT id FROM public.grupo_economico WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $lock->execute([$id]);
            if (!$lock->fetchColumn()) {
                throw new DomainException('Grupo não encontrado ou já arquivado.');
            }
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $validos = $db->prepare("SELECT p.id FROM pessoa p WHERE p.id IN ($placeholders) AND p.deleted_at IS NULL AND EXISTS (SELECT 1 FROM pessoa_grupo pg WHERE pg.pessoa_id = p.id AND pg.grupo_id = ?) ORDER BY p.id FOR UPDATE");
        $validos->execute(array_merge($ids, [(int) Grupo::CLIENTE]));
        if (count($validos->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
            throw new DomainException('Uma ou mais empresas selecionadas não são clientes válidos no cadastro.');
        }
        $aviso = self::avisoDivergencias($ids, true);
        if ($aviso !== null) {
            throw new DomainException($aviso);
        }
        if ($id === null) {
            $query = $db->prepare('INSERT INTO public.grupo_economico (nome) VALUES (?) RETURNING id');
            $query->execute([trim($nome)]);
            $id = (int) $query->fetchColumn();
        } else {
            $query = $db->prepare('UPDATE public.grupo_economico SET nome = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $query->execute([trim($nome), $id]);
            $query = $db->prepare('DELETE FROM public.grupo_economico_cliente WHERE grupo_id = ?');
            $query->execute([$id]);
        }
        $query = $db->prepare('INSERT INTO public.grupo_economico_cliente (grupo_id, pessoa_id) VALUES (?, ?)');
        foreach ($ids as $pessoaId) {
            $query->execute([$id, $pessoaId]);
        }
        return $id;
    }

    /** Chamada dentro de uma transação do minicrm. */
    public static function arquivar(int $id): void
    {
        $db = TTransaction::get();
        $query = $db->prepare('SELECT id FROM public.grupo_economico WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
        $query->execute([$id]);
        if (!$query->fetchColumn()) {
            throw new DomainException('Grupo não encontrado ou já arquivado.');
        }
        $query = $db->prepare('UPDATE public.grupo_economico SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $query->execute([$id]);
        $query = $db->prepare('DELETE FROM public.grupo_economico_cliente WHERE grupo_id = ?');
        $query->execute([$id]);
    }
}
