<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?></title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; color: #172033; background: #f4f6fa; }
        body { margin: 0; }
        main { max-width: 1200px; margin: 2rem auto; padding: 0 1rem; }
        h1, h2 { line-height: 1.2; }
        a { color: #175cd3; }
        .panel { background: #fff; border: 1px solid #dfe3eb; border-radius: .5rem; padding: 1rem; margin: 1rem 0; }
        .filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .75rem; align-items: end; }
        label { display: grid; gap: .25rem; font-size: .9rem; }
        input, button { box-sizing: border-box; min-height: 2.5rem; padding: .5rem; font: inherit; }
        button { cursor: pointer; border: 0; border-radius: .25rem; background: #175cd3; color: #fff; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: .65rem; border-bottom: 1px solid #e6e9ef; text-align: left; vertical-align: top; }
        th { white-space: nowrap; }
        .table-wrap { overflow-x: auto; }
        .notice { padding: .75rem; border-radius: .25rem; background: #fff4e5; }
        .pagination { display: flex; justify-content: space-between; gap: 1rem; margin-top: 1rem; }
        pre { overflow: auto; padding: 1rem; background: #f4f6fa; border-radius: .25rem; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: .5rem 1rem; }
        dt { font-weight: 700; }
        .diff-added { background: #eefbf2; }
        .diff-removed { background: #fff1f0; }
        .diff-changed { background: #fff8e6; }
        @media (max-width: 640px) { main { margin-top: 1rem; } }
    </style>
</head>
<body>
<main>
    <?= $content ?>
</main>
</body>
</html>
