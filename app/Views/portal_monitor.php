<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Portal monitoring</title>
    <style>
        body { margin: 2rem auto; padding: 0 1rem; max-width: 46rem; color: #173747; font: 1rem/1.5 system-ui,sans-serif; }
        table { width: 100%; border-collapse: collapse; }
        th,td { padding: .65rem; text-align: left; border-bottom: 1px solid #c9d9df; overflow-wrap: anywhere; }
        th:last-child,td:last-child { text-align: right; }
        strong { color: #ac3610; }
        a { color: #006676; }
    </style>
</head>
<body>
<main>
    <h1>Portal monitoring</h1>
    <p>Last 15 minutes ending <?= esc($utc) ?> UTC · <a href="">Refresh</a></p>
    <p>Logging status <b><?= esc($status) ?></b> · <?= (int)$alerts ?> alert events</p>
    <?php if ($status === 'degraded'): ?>
        <strong>Records may be missing. Check disk space, log permissions and the PHP error log.</strong>
    <?php endif; ?>
    <?php if ($alerts): ?>
        <p>Review the portal monitor files and PHP error log for related events.</p>
    <?php endif; ?>
    <table>
        <thead><tr><th scope="col">Event</th><th scope="col">Count</th></tr></thead>
        <tbody>
        <?php foreach ($counts as $event => $count): ?>
            <tr><td><?= esc($event) ?></td><td><?= (int)$count ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$counts): ?><tr><td colspan="2">No recent activity recorded.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <p>One request can generate several events. A quiet log does not confirm availability.</p>
</main>
</body>
</html>
