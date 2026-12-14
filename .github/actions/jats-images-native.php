<?php
// The matrix runs this after installing OJS in its disposable database.
use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\studioIntegration\classes\Core\JatsArticleImages;
use APP\plugins\generic\studioIntegration\StudioIntegrationApiController;
use APP\plugins\generic\studioIntegration\StudioIntegrationApiHandler;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\Registry;
use PKP\security\Role;

$journalId = DB::table('journals')->insertGetId(['path' => 'images-' . bin2hex(random_bytes(5)), 'primary_locale' => 'en'], 'journal_id');
$journal = Application::getContextDAO()->getById($journalId);
$journal->setData('supportedSubmissionLocales', ['en']);
$journal->setData('supportedSubmissionMetadataLocales', ['en']);
$request = Application::get()->getRequest();
$request->getRouter()->_context = $journal;
$adminId = DB::table('users')->where('username', 'omi_ci_admin')->value('user_id');
$group = DB::table('user_groups')->insertGetId(['context_id' => $journalId, 'role_id' => Role::ROLE_ID_MANAGER], 'user_group_id');
DB::table('user_user_groups')->insert(['user_id' => $adminId, 'user_group_id' => $group, 'date_start' => '2020-01-01']);
$user = Repo::user()->get($adminId);
Registry::set('user', $user);
$plugin->updateSetting($journalId, 'enabled', true, 'bool');
$plugin->updateSetting($journalId, 'installationId', 'native-images', 'string');
$issueId = DB::table('issues')->insertGetId(['journal_id' => $journalId], 'issue_id');
$genreId = DB::table('genres')->insertGetId(['context_id' => $journalId, 'seq' => 1], 'genre_id');
$controller = new StudioIntegrationApiController($plugin);
$send = static function (array $body) use ($controller): array {
    $response = $controller->publicationArtifact(\Illuminate\Http\Request::create('/publicationArtifact', 'POST', $body));
    $result = $response->getData(true);
    if ($response->getStatusCode() !== 200) throw new RuntimeException('Native transfer failed: ' . json_encode($result));
    return $result;
};
$article = static function () use ($journalId, $issueId): array {
    $sid = DB::table('submissions')->insertGetId(['context_id' => $journalId, 'stage_id' => WORKFLOW_STAGE_ID_PRODUCTION,
        'locale' => 'en', 'status' => Submission::STATUS_SCHEDULED], 'submission_id');
    $pid = DB::table('publications')->insertGetId(['submission_id' => $sid, 'issue_id' => $issueId,
        'version' => 1, 'status' => Submission::STATUS_SCHEDULED], 'publication_id');
    DB::table('submissions')->where('submission_id', $sid)->update(['current_publication_id' => $pid]);
    return ['submissionId' => $sid, 'publicationId' => $pid, 'manuscriptId' => 'article-' . $sid,
        'expectedIssueId' => $issueId, 'expectedInstallationId' => 'native-images'];
};
$upload = static function ($target, $png, $mediaType = 'image/png') use ($send, $genreId) {
    $inspected = $send(['action' => 'inspect'] + $target);
    if (($inspected['nativeJats']['imageTransfer']['svg']['profile'] ?? null) !== 'omi-svg-static/1') {
        throw new RuntimeException('Native SVG profile was not advertised by this installation');
    }
    $digest = hash('sha256', base64_decode($png));
    $url = str_replace('OMI_IMAGE_SHA256', $digest, $inspected['nativeJats']['imageUrlTemplate']);
    $xml = '<?xml version="1.0"?><article dtd-version="1.4" xml:lang="en" xmlns:xlink="http://www.w3.org/1999/xlink">'
        . '<front><article-meta><title-group><article-title>Illustration</article-title></title-group><contrib-group><contrib><string-name>Editor</string-name></contrib></contrib-group><abstract/></article-meta></front>'
        . '<body><fig><alt-text>Pixel</alt-text><graphic xlink:href="' . htmlspecialchars($url, ENT_XML1) . '"/></fig></body></article>';
    return $send($target + ['action' => 'transfer', 'confirmed' => true, 'nativeJats' => true, 'locale' => 'en', 'genreId' => $genreId,
        'format' => 'jats', 'mediaType' => 'application/xml', 'fileName' => 'article.xml', 'artifactBase64' => base64_encode($xml),
        'build' => buildManifest('jats', 'application/xml', 'article.xml', $xml, $target['manuscriptId']),
        'expectedWorkflowToken' => $inspected['workflowToken'], 'jatsImages' => [
            ['fileName' => $mediaType === 'image/svg+xml' ? 'abra.svg' : 'abra.png', 'contentBase64' => $png, 'sha256' => $digest, 'mediaType' => $mediaType],
        ]]);
};
$readBack = static function ($target, $receipt, $png) use ($request, $plugin) {
    $sid = $target['submissionId'];
    $pid = $target['publicationId'];
    $digest = hash('sha256', base64_decode($png));
    $native = Repo::jats()->getJatsFile($pid, $sid, []);
    $proof = Repo::submissionFile()->get($receipt['submissionFileId'], $sid);
    if ($native->isDefaultContent || $native->submissionFile->getId() != $receipt['nativeJatsFileId'] ||
        $native->submissionFile->getData('fileId') != $proof->getData('fileId') ||
        Repo::galley()->get($receipt['galleyId'])->getData('submissionFileId') != $proof->getId()) {
        throw new RuntimeException('Stored native XML and galley mismatch');
    }
    $dom = new DOMDocument();
    $dom->loadXML($native->jatsContent, LIBXML_NONET);
    $url = $dom->getElementsByTagName('graphic')->item(0)->getAttributeNS('http://www.w3.org/1999/xlink', 'href');
    if ($url !== str_replace('OMI_IMAGE_SHA256', $digest, JatsArticleImages::urlTemplate($request, $request->getContext(), $sid, $pid))) {
        throw new RuntimeException('Native JATS link does not match the article and image');
    }
    // Capture the redirect handed to the native ArticleHandler. OJS enforces its normal download policy there.
    $reader = new class($request) {
        public function __construct(private $request) {}
        public function getUser() { return $this->request->getUser(); }
        public function getContext() { return $this->request->getContext(); }
        public function redirect($context, $page, $operation, $path) {
            if ($page !== 'article' || $operation !== 'download') throw new RuntimeException('Wrong reader destination');
            return $path;
        }
    };
    $path = (new StudioIntegrationApiHandler($plugin))->jatsImage([(string)$sid, (string)$pid, $digest], $reader);
    $attached = JatsArticleImages::attached($sid, $proof->getId(), 'en');
    if (count($attached) !== 1 || !isset($attached[$digest]) ||
        $path !== [Repo::submission()->get($sid)->getBestId(), 'version', (string)$pid,
            Repo::galley()->get($receipt['galleyId'])->getBestGalleyId(), (string)$attached[$digest]->getId()]) {
        throw new RuntimeException('Resolved URL points to a different file');
    }
    $store = app()->get('file');
    if ($store->fs->read($store->get($attached[$digest]->getData('fileId'))->path) !== base64_decode($png)) {
        throw new RuntimeException('Readback bytes differ from the original figure');
    }
    return $path;
};
$red = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
$blue = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYPgPAAEDAQAIicLsAAAAAElFTkSuQmCC';
$green = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNg+M8AAAICAQB7CYF4AAAAAElFTkSuQmCC';
$a = $article();
$b = $article();
$first = $upload($a, $red);
$second = $upload($b, $blue);
$readBack($a, $first, $red);
$bluePath = $readBack($b, $second, $blue);
$retry = $upload($a, $red);
if (!$retry['unchanged'] || $retry['submissionFileId'] !== $first['submissionFileId']) throw new RuntimeException('Duplicate on retry');
$replacement = $upload($a, $green);
$readBack($a, $replacement, $green);
if ($readBack($b, $second, $blue) !== $bluePath) throw new RuntimeException('Article B changed on replacement of article A');
echo "Native OJS JATS readback passed for two same-named figures, retry and isolated replacement.\n";

// Actual installed OJS storage/association/stream interfaces exercise the post-authorization hook.
// HTTP subscription and embargo policy still belongs to the native ArticleHandler before this hook.
$svgCorpus = json_decode(file_get_contents($plugin->getPluginPath() . '/tests/fixtures/omi-svg-static-v1.json'), true, 64, JSON_THROW_ON_ERROR);
$svg = $svgCorpus['cases'][1]['svg'];
$vectorReceipt = $upload($a, base64_encode($svg), 'image/svg+xml');
$vectorPath = $readBack($a, $vectorReceipt, base64_encode($svg));
$articleRecord = Repo::submission()->get($a['submissionId']);
$galleyRecord = Repo::galley()->get($vectorReceipt['galleyId']);
ob_start();
$handled = $plugin->downloadJatsImage('ArticleHandler::download', [$articleRecord, $galleyRecord, (int)end($vectorPath)]);
$served = ob_get_clean();
if (!$handled || $served !== $svg) throw new RuntimeException('Native SVG readback changed vector bytes or failed the download hook');
if (!$upload($a, base64_encode($svg), 'image/svg+xml')['unchanged']) throw new RuntimeException('Native SVG retry duplicated its proof');
if ($readBack($b, $second, $blue) !== $bluePath) throw new RuntimeException('Vector replacement changed article B');
echo "Native SVG storage, digest, exact proof association, hook and retry checks passed.\n";
