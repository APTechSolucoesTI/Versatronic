-- Executar no banco da conexão Adianti `permission` (PostgreSQL).
BEGIN;
SET LOCAL lock_timeout = '5s';
LOCK TABLE system_program, system_group_program, system_user_program IN SHARE ROW EXCLUSIVE MODE;

INSERT INTO system_program (id, name, controller)
SELECT COALESCE(MAX(id), 0) + 1, 'Grupo Econômico', 'GrupoEconomicoList'
FROM system_program
HAVING NOT EXISTS (SELECT 1 FROM system_program WHERE controller = 'GrupoEconomicoList');

-- A gestão comercial de clientes é a permissão de partida. O novo programa pode ser ajustado em Administração.
WITH grupos AS (
    SELECT DISTINCT gp.system_group_id
    FROM system_group_program gp
    JOIN system_program p ON p.id = gp.system_program_id
    WHERE p.controller = 'RepresentanteDivergenteHeaderList'
      AND COALESCE(NULLIF(btrim(gp.actions), ''), '{}') IN ('{}', '[]')
), programa AS (
    SELECT id FROM system_program WHERE controller = 'GrupoEconomicoList' ORDER BY id LIMIT 1
)
INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + row_number() OVER (ORDER BY g.system_group_id),
       g.system_group_id, p.id
FROM grupos g CROSS JOIN programa p
WHERE NOT EXISTS (
    SELECT 1 FROM system_group_program gp WHERE gp.system_group_id = g.system_group_id AND gp.system_program_id = p.id
);

WITH usuarios AS (
    SELECT DISTINCT up.system_user_id
    FROM system_user_program up
    JOIN system_program p ON p.id = up.system_program_id
    WHERE p.controller = 'RepresentanteDivergenteHeaderList'
), programa AS (
    SELECT id FROM system_program WHERE controller = 'GrupoEconomicoList' ORDER BY id LIMIT 1
)
INSERT INTO system_user_program (id, system_user_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_user_program) + row_number() OVER (ORDER BY u.system_user_id),
       u.system_user_id, p.id
FROM usuarios u CROSS JOIN programa p
WHERE NOT EXISTS (
    SELECT 1 FROM system_user_program up WHERE up.system_user_id = u.system_user_id AND up.system_program_id = p.id
);

COMMIT;
