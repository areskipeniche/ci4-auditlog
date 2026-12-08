<p><a href="<?= esc($baseUrl) ?>">&larr; Voltar à lista</a></p>
<h1>Registro de auditoria #<?= esc((string) $entry['id']) ?></h1>

<section class="panel">
    <dl>
        <dt>Data</dt><dd><?= esc((string) $entry['created_at']) ?></dd>
        <dt>Ação</dt><dd><?= esc((string) $entry['action']) ?></dd>
        <dt>Tabela</dt><dd><?= esc((string) $entry['table_name']) ?></dd>
        <dt>ID do registro</dt><dd><?= esc((string) ($entry['record_id'] ?? '—')) ?></dd>
        <dt>Ator</dt><dd><?= esc((string) ($entry['actor_id'] ?? '—')) ?></dd>
        <dt>Nível de acesso</dt><dd><?= esc((string) ($entry['access_level'] ?? '—')) ?></dd>
        <dt>Grupos</dt><dd><?= esc(implode(', ', $entry['roles'] ?? [])) ?></dd>
        <dt>Revertido em</dt><dd><?= esc((string) ($entry['reverted_at'] ?? '—')) ?></dd>
        <dt>Revertido por</dt><dd><?= esc((string) ($entry['reverted_by'] ?? '—')) ?></dd>
    </dl>
</section>

<section class="panel">
    <h2>Diferenças</h2>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Campo</th>
                <th>Alteração</th>
                <th>Valor anterior</th>
                <th>Valor atual</th>
            </tr>
            </thead>
            <tbody>
            <?php
            $statusLabels = [
                'added'   => 'Adicionado',
                'removed' => 'Removido',
                'changed' => 'Alterado',
            ];
            $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            ?>
            <?php foreach ($changes as $change): ?>
                <tr class="diff-<?= esc($change['status']) ?>">
                    <td><?= esc($change['field']) ?></td>
                    <td><?= esc($statusLabels[$change['status']]) ?></td>
                    <td><?= $change['hasOld'] ? esc(json_encode($change['old'], $jsonFlags)) : '—' ?></td>
                    <td><?= $change['hasNew'] ? esc(json_encode($change['new'], $jsonFlags)) : '—' ?></td>
                </tr>
            <?php endforeach ?>
            <?php if ($changes === []): ?>
                <tr><td colspan="4">Este evento não contém diferenças de campos.</td></tr>
            <?php endif ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <h2>Contexto</h2>
    <pre><?= esc(json_encode($entry['context'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?></pre>
</section>
