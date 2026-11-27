<?php
use Statamic\Facades\Entry;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$page = Entry::find('99baf60f-f442-472c-b5fd-a7db3f4d6264');
if (!$page || rtrim($page->site()->absoluteUrl(),'/') !== 'http://localhost:18752') { throw new RuntimeException('Local Pages fixture required.'); }
$tree = $page->structure()->in($page->locale());
$branches = $tree->fileData()['tree'];
// The starter homepage can receive a UUID while its tree still references the original "home" ID.
if (($branches[0]['entry'] ?? null) === 'home' && !Entry::find('home')) {
    $home = $page->collection()->queryEntries()->where('slug','home')->where('site',$page->locale())->first();
    if (!$home) { throw new RuntimeException('Missing starter homepage.'); }
    $branches[0]['entry'] = $home->id();
    $tree->tree($branches);
    if (!$tree->save()) { throw new RuntimeException('Could not restore the starter homepage reference.'); }
}
