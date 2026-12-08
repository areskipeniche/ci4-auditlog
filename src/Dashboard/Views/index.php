<h1>Audit log</h1>

<?php $exportQuery = http_build_query($filters); ?>
<p>
    <a href="<?= esc($baseUrl . '/export/csv' . ($exportQuery === '' ? '' : '?' . $exportQuery)) ?>">Exportar CSV</a>
    |
    <a href="<?= esc($baseUrl . '/export/json' . ($exportQuery === '' ? '' : '?' . $exportQuery)) ?>">Exportar JSON</a>
</p>

<form class="panel filters" method="get" action="<?= esc($baseUrl) ?>">
    <?php foreach ([
        'action'       => 'Ação',
        'table_name'   => 'Tabela',
        'record_id'    => 'ID do registro',
        'actor_id'     => 'ID do ator',
        'access_level' => 'Nível de acesso',
    ] as $field => $label): ?>
        <label>
            <?= esc($label) ?>
            <input name="<?= esc($field) ?>" value="<?= esc($filters[$field] ?? '') ?>">
        </label>
    <?php endforeach ?>
    <label>
        Data inicial
        <input type="date" name="from" value="<?= esc($filters['from'] ?? '') ?>">
    </label>
    <label>
        Data final
        <input type="date" name="to" value="<?= esc($filters['to'] ?? '') ?>">
    </label>
    <input type="hidden" name="per_page" value="<?= esc((string) $perPage) ?>">
    <button type="submit">Filtrar</button>
</form>

<?php if ($error !== null): ?>
    <p class="notice" role="alert"><?= esc($error) ?></p>
<?php endif ?>

<section class="panel">
    <p><?= esc((string) $total) ?> registro(s) — página <?= esc((string) $page) ?> de <?= esc((string) $pages) ?></p>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Data</th>
                <th>Ação</th>
                <th>Tabela</th>
                <th>Registro</th>
                <th>Ator</th>
                <th>Nível</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><?= esc((string) $item['created_at']) ?></td>
                    <td><a href="<?= esc($baseUrl . '/' . $item['id']) ?>"><?= esc((string) $item['action']) ?></a></td>
                    <td><?= esc((string) $item['table_name']) ?></td>
                    <td><?= esc((string) ($item['record_id'] ?? '—')) ?></td>
                    <td><?= esc((string) ($item['actor_id'] ?? '—')) ?></td>
                    <td><?= esc((string) ($item['access_level'] ?? '—')) ?></td>
                </tr>
            <?php endforeach ?>
            <?php if ($items === []): ?>
                <tr><td colspan="6">Nenhum registro encontrado.</td></tr>
            <?php endif ?>
            </tbody>
        </table>
    </div>

    <nav class="pagination" aria-label="Paginação">
        <?php if ($page > 1): ?>
            <a href="<?= esc($baseUrl . '?' . http_build_query([...$filters, 'per_page' => $perPage, 'page' => $page - 1])) ?>">Anterior</a>
        <?php else: ?>
            <span></span>
        <?php endif ?>
        <?php if ($page < $pages): ?>
            <a href="<?= esc($baseUrl . '?' . http_build_query([...$filters, 'per_page' => $perPage, 'page' => $page + 1])) ?>">Próxima</a>
        <?php endif ?>
    </nav>
</section>
