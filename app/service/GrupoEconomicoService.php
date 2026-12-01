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
        $where = 'g.deleted_at IS NULL AND (LOWER(g.nome) LIKE LOWER(:busca) OR EXISTS (SELECT 1 FROM public.grupo_economico_cliente m JOIN pessoa p ON p.id = m.pessoa_id WHERE m.grupo_id = g.id AND LOWER(p.razao_social) LIKE LOWER(:empresa)))';
        $params = [':busca' => '%' . $busca . '%', ':empresa' => '%' . $busca . '%'];
        $count = $db->prepare("SELECT COUNT(*) FROM public.grupo_economico g WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        if ($total && $offset >= $total) {
            $offset = (int) (floor(($total - 1) / 20) * 20);
        }
        $query = $db->prepare("SELECT g.id, g.nome, p.razao_social AS principal, (SELECT COUNT(*) FROM public.grupo_economico_cliente m WHERE m.grupo_id = g.id) AS empresas FROM public.grupo_economico g LEFT JOIN pessoa p ON p.id = g.cliente_principal_id WHERE $where ORDER BY g.nome, g.id LIMIT 20 OFFSET $offset");
        $query->execute($params);
        return ['items' => $query->fetchAll(PDO::FETCH_OBJ), 'total' => $total, 'offset' => $offset];
    }

    public static function obter(int $id): array
    {
        $db = TTransaction::get();
        $query = $db->prepare('SELECT id, nome, cliente_principal_id FROM public.grupo_economico WHERE id = ? AND deleted_at IS NULL');
        $query->execute([$id]);
        $grupo = $query->fetch(PDO::FETCH_ASSOC);
        if (!$grupo) {
            throw new DomainException('Grupo não encontrado ou já arquivado.');
        }
        $query = $db->prepare('SELECT pessoa_id FROM public.grupo_economico_cliente WHERE grupo_id = ? ORDER BY pessoa_id');
        $query->execute([$id]);
        $grupo['empresas'] = array_values(array_filter($query->fetchAll(PDO::FETCH_COLUMN), static function ($pessoaId) use ($grupo) {
            return (int) $pessoaId !== (int) $grupo['cliente_principal_id'];
        }));
        return $grupo;
    }

    /** Chamada dentro de uma transação do minicrm. */
    public static function salvar($id, $nome, $principal, $empresas): int
    {
        $id = $id === '' || $id === null ? null : self::id($id);
        if (!is_string($nome) || trim($nome) === '' || mb_strlen(trim($nome)) > 150) {
            throw new DomainException('Informe o nome do grupo com até 150 caracteres.');
        }
        $principal = self::id($principal);
        if (!is_array($empresas) || count($empresas) > 1000) {
            throw new DomainException('Selecione as empresas vinculadas.');
        }
        $ids = array_values(array_unique(array_merge([$principal], array_map([self::class, 'id'], $empresas))));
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
        if ($id === null) {
            $query = $db->prepare('INSERT INTO public.grupo_economico (nome, cliente_principal_id, created_at, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) RETURNING id');
            $query->execute([trim($nome), $principal]);
            $id = (int) $query->fetchColumn();
        } else {
            $query = $db->prepare('UPDATE public.grupo_economico SET nome = ?, cliente_principal_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $query->execute([trim($nome), $principal, $id]);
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
        $query = $db->prepare('UPDATE public.grupo_economico SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP, cliente_principal_id = NULL WHERE id = ?');
        $query->execute([$id]);
        $query = $db->prepare('DELETE FROM public.grupo_economico_cliente WHERE grupo_id = ?');
        $query->execute([$id]);
    }
}
