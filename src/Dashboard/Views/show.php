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
    <h2>Valores anteriores</h2>
    <pre><?= esc(json_encode($entry['old_values'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?></pre>
</section>

<section class="panel">
    <h2>Novos valores</h2>
    <pre><?= esc(json_encode($entry['new_values'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?></pre>
</section>

<section class="panel">
    <h2>Contexto</h2>
    <pre><?= esc(json_encode($entry['context'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?></pre>
</section>
