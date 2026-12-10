<?php
// Called only by the disposable native OJS matrix after the PKP bootstrap.
use APP\file\IssueFileManager;
use APP\plugins\generic\studioIntegration\classes\Core\IssueGalleyTransfer;
use Illuminate\Support\Facades\DB;
use PKP\db\DAORegistry;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__ . '/../../tests/artifact-build-fixture.php';
$journal = DB::table('journals')->insertGetId(['path' => 'omi-' . bin2hex(random_bytes(6)), 'primary_locale' => 'en'], 'journal_id');
$issue = DB::table('issues')->insertGetId(['journal_id' => $journal], 'issue_id');
$manager = new IssueFileManager($issue);
try {
    $target = ['action' => 'inspect', 'issueId' => $issue, 'contextId' => $journal,
        'installationId' => 'fixture', 'locale' => 'en', 'manuscriptId' => 'manuscript-1'];
    $send = function (string $content, string $state) use ($target) {
        $bytes = "%PDF-1.7\n" . $content . "\n%%EOF";
        return IssueGalleyTransfer::handle(array_merge($target, ['action' => 'transfer', 'expectedState' => $state,
            'fileName' => 'issue.pdf', 'artifactBase64' => base64_encode($bytes), 'confirmed' => true,
            'build' => buildManifest('pdf-print', 'application/pdf', 'issue.pdf', $bytes)]), 'pdf');
    };
    $initial = IssueGalleyTransfer::handle($target, 'pdf')['state'];
    $first = $send('full issue', $initial);
    $current = IssueGalleyTransfer::handle($target, 'pdf')['state'];
    $repeat = $send('full issue', $current);
    $updated = $send('updated issue', $current);
    $galleys = DAORegistry::getDAO('IssueGalleyDAO')->getByIssueId($issue);
    $galley = $galleys[$first['issueGalleyId']];
    $path = $manager->getFilesDir() . $manager->contentTypeToPath($galley->getContentType()) . '/' . $galley->getServerFileName();
    if (count($galleys) !== 1 || $repeat !== $first || $updated['issueGalleyId'] !== $first['issueGalleyId'] ||
        $updated['issueFileId'] === $first['issueFileId'] || hash_file('sha256', $path) !== $updated['sha256']) {
        throw new RuntimeException('Issue galley, file identity, or saved PDF bytes differ.');
    }
    try {
        $send('stale', $initial);
        throw new RuntimeException('Stale issue PDF was accepted.');
    } catch (HttpExceptionInterface $error) {
        if ($error->getStatusCode() !== 409) throw $error;
    }
    $html = '<!doctype html><html lang="hu"><head><meta charset="utf-8"><title>Lapszám</title></head><body><h1>Lapszám</h1><p>Olvasható szöveg.</p></body></html>';
    $inspectHtml = IssueGalleyTransfer::handle($target, 'html');
    $htmlReceipt = IssueGalleyTransfer::handle(array_merge($target, ['action' => 'transfer', 'expectedState' => $inspectHtml['state'],
        'fileName' => 'issue.html', 'artifactBase64' => base64_encode($html), 'confirmed' => true,
        'build' => buildManifest('html', 'text/html;charset=utf-8', 'issue.html', $html)]), 'html');
    $galleys = DAORegistry::getDAO('IssueGalleyDAO')->getByIssueId($issue);
    $htmlGalley = $galleys[$htmlReceipt['issueGalleyId']];
    if (count($galleys) !== 2 || $htmlGalley->getFileType() !== 'text/html' ||
        $htmlGalley->getId() === $galley->getId() || $htmlReceipt['sha256'] !== hash('sha256', $html)) {
        throw new RuntimeException('Issue HTML and PDF must be independent native galleys.');
    }
    DB::table('issues')->where('issue_id', $issue)->update(['published' => 1]);
    try {
        IssueGalleyTransfer::handle($target, 'pdf');
        throw new RuntimeException('Published issue accepted.');
    } catch (HttpExceptionInterface $error) {
        if ($error->getStatusCode() !== 409) throw $error;
    }
} finally {
    $manager->deleteIssueTree();
    DB::table('journals')->where('journal_id', $journal)->delete();
}
echo "Native planned-issue PDF creation, retry, replacement and guards passed.\n";
