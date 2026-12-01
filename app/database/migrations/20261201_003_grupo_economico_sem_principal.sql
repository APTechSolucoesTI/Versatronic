BEGIN;
SET LOCAL lock_timeout = '5s';

-- O vínculo da antiga principal já existe na tabela de integrantes.
ALTER TABLE public.grupo_economico DROP COLUMN cliente_principal_id;

CREATE VIEW public.view_grupo_economico_empresa AS
WITH documentos AS (
    SELECT id, razao_social, deleted_at,
           regexp_replace(upper(cpf_cnpj), '[./[:space:]-]', '', 'g') AS documento_busca
    FROM public.pessoa
), formatados AS (
    SELECT id, razao_social, deleted_at, documento_busca,
           CASE
               WHEN documento_busca ~ '^[A-Z0-9]{12}[0-9]{2}$' THEN
                   regexp_replace(documento_busca, '^(.{2})(.{3})(.{3})(.{4})(.{2})$', '\1.\2.\3/\4-\5')
               WHEN documento_busca ~ '^[0-9]{11}$' THEN
                   regexp_replace(documento_busca, '^(.{3})(.{3})(.{3})(.{2})$', '\1.\2.\3-\4')
               ELSE NULLIF(documento_busca, '')
           END AS documento_formatado
    FROM documentos
)
SELECT id, razao_social, deleted_at, documento_busca, documento_formatado,
       concat_ws(' — ', documento_formatado, razao_social) AS rotulo
FROM formatados;

COMMIT;
