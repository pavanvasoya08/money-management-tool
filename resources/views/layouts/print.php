<!doctype html>
<html lang="en">
<head>
<?= $view->partial('partials/head', ['title' => $title ?? '']) ?>
</head>
<body class="print-body">
<main class="print-sheet"><?= $content ?></main>
<?= $view->partial('partials/scripts') ?>
</body>
</html>
