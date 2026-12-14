<?php
declare(strict_types=1);
namespace PKP\plugins { class GenericPlugin {} }
namespace APP\handler { class Handler { public function __construct() {} } }
namespace APP\submission { class Submission { public const STATUS_PUBLISHED = 3; } }
namespace PKP\submissionFile { class SubmissionFile { public const SUBMISSION_FILE_PROOF = 10, SUBMISSION_FILE_DEPENDENT = 20; } }
namespace Symfony\Component\HttpKernel\Exception { class HttpException extends \RuntimeException { public function __construct(int $status) { parent::__construct('Hidden', $status); } } }
namespace APP\core {
    class Application {
        public const ROUTE_PAGE = 1, ASSOC_TYPE_REPRESENTATION = 2, ASSOC_TYPE_SUBMISSION_FILE = 3;
        public static function get() { return new self(); }
        public function getRequest() { return \State::$request; }
    }
}
namespace APP\facades {
    class Repo {
        public static function submissionFile() { return new \Repository('files'); }
        public static function submission() { return new \Repository('submissions'); }
        public static function publication() { return new \Repository('publications'); }
    }
}
namespace APP\plugins\generic\studioIntegration {
    function header(string $header, ...$args): void { \State::$headers[] = $header; }
}
namespace {
    use APP\core\Application;
    use APP\plugins\generic\studioIntegration\classes\Core\JatsArticleImages;
    use APP\plugins\generic\studioIntegration\StudioIntegrationApiHandler;
    use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
    use PKP\submissionFile\SubmissionFile;
    use Symfony\Component\HttpKernel\Exception\HttpException;
    require dirname(__DIR__) . '/StudioIntegrationPlugin.php';
    require dirname(__DIR__) . '/StudioIntegrationApiHandler.php';
    function abort(int $status): never { throw new HttpException($status); }
    function app() { return new class { public function get($service) { return new Store(); } }; }
    class Record {
        public function __construct(public array $data) {}
        public function getId() { return $this->data['id']; }
        public function getData($key, $locale = null) { $value = $this->data[$key] ?? null; return $locale && is_array($value) ? ($value[$locale] ?? null) : $value; }
        public function getBestId() { return (string)$this->getId(); }
        public function getBestGalleyId() { return (string)$this->getId(); }
        public function getPath() { return 'sample'; }
    }
    class Repository {
        public function __construct(private string $table) {}
        public function get($id, $scope = null) { return State::$rows[$this->table][$id] ?? null; }
        public function canPreview($user, $submission) { return State::$preview; }
        public function getCollector() {
            return new class(State::$rows[$this->table]) {
                public function __construct(private array $rows) {}
                private function match($key, $values) { $this->rows = array_filter($this->rows, fn($item) => in_array($item->getData($key), $values, true)); return $this; }
                public function filterBySubmissionIds($ids) { return $this->match('submissionId', $ids); }
                public function filterByFileStages($stages) { return $this->match('fileStage', $stages); }
                public function includeDependentFiles() { return $this; }
                public function filterByAssoc($type, $ids) { return $this->match('assocType', [$type])->match('assocId', $ids); }
                public function getMany() { return $this->rows; }
            };
        }
    }
    class Store {
        public $fs;
        public function __construct() { $this->fs = $this; }
        public function get($id) { return isset(State::$stored[$id]) ? (object)State::$stored[$id] : null; }
        public function read($path) { State::$reads++; foreach (State::$stored as $file) if ($file['path'] === $path) return $file['bytes']; throw new RuntimeException('Missing file'); }
        public function readStream($path) {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $this->read($path));
            rewind($stream);
            return $stream;
        }
        public function fileSize($path) { foreach (State::$stored as $file) if ($file['path'] === $path) return $file['size'] ?? strlen($file['bytes']); throw new RuntimeException('Missing file'); }
    }
    class Request {
        public function getContext() { return State::$context; }
        public function getUser() { return State::$user; }
        public function getDispatcher() { return $this; }
        public function url($request, $route, $journal, $page, $operation, $path) { return 'https://journal.example/index.php/' . implode('/', [$journal, $page, $operation, ...$path]); }
        public function redirect($context, $page, $operation, $path) { return [$page, $operation, $path]; }
    }
    class State {
        public static array $rows, $stored, $headers;
        public static $request, $context, $user, $article, $galley;
        public static int $reads;
        public static bool $preview;
        public static string $svg, $digest;
        public static function reset(?string $bytes = null, string $extension = 'svg'): void {
            self::$request = new Request();
            self::$context = new Record(['id' => 1]);
            self::$user = null;
            self::$headers = []; self::$reads = 0; self::$preview = false;
            self::$svg = $bytes ?? '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><path d="M0 0C5 0 35 20 40 20" fill="none" stroke="black"/></svg>';
            self::$digest = hash('sha256', self::$svg);
            self::$galley = new Record(['id' => 5, 'urlPath' => 'omi-jats-' . str_repeat('a', 40), 'publicationId' => 13, 'submissionFileId' => 30]);
            self::$article = new Record(['id' => 12, 'contextId' => 1, 'locale' => 'hu', 'status' => 3]);
            $url = str_replace('OMI_IMAGE_SHA256', self::$digest, JatsArticleImages::urlTemplate(self::$request, self::$context, 12, 13));
            $xml = '<article xmlns:xlink="http://www.w3.org/1999/xlink"><body><fig><graphic xlink:href="' . $url . '"/></fig></body></article>';
            self::$rows = [
                'submissions' => [12 => self::$article],
                'publications' => [13 => new Record(['id' => 13, 'submissionId' => 12, 'status' => 3, 'galleys' => [self::$galley]])],
                'files' => [
                    30 => new Record(['id' => 30, 'submissionId' => 12, 'fileId' => 1, 'fileStage' => SubmissionFile::SUBMISSION_FILE_PROOF,
                        'assocType' => Application::ASSOC_TYPE_REPRESENTATION, 'assocId' => 5, 'name' => ['hu' => 'omi-jats-' . hash('sha256', $xml) . '.xml']]),
                    31 => new Record(['id' => 31, 'submissionId' => 12, 'fileId' => 2, 'fileStage' => SubmissionFile::SUBMISSION_FILE_DEPENDENT,
                        'assocType' => Application::ASSOC_TYPE_SUBMISSION_FILE, 'assocId' => 30, 'name' => ['hu' => 'omi-' . self::$digest . '-figure.' . $extension]]),
                ],
            ];
            self::$stored = [1 => ['path' => 'proof.xml', 'bytes' => $xml], 2 => ['path' => 'image.' . $extension, 'bytes' => self::$svg]];
        }
    }
    $plugin = new StudioIntegrationPlugin();
    $handler = new StudioIntegrationApiHandler($plugin);
    $count = 0;
    State::reset();
    ob_start();
    $handled = $plugin->downloadJatsImage('ArticleHandler::download', [State::$article, State::$galley, 31]);
    $output = ob_get_clean();
    if (!$handled || $output !== State::$svg) throw new LogicException('SVG native download changed bytes');
    foreach (['Content-Type: image/svg+xml; charset=UTF-8', 'Content-Length: ' . strlen(State::$svg),
        "Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
        'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store, max-age=0', 'Referrer-Policy: no-referrer'] as $header) {
        if (!in_array($header, State::$headers, true)) throw new LogicException('Missing SVG response protection: ' . $header);
    }
    $count++;
    foreach ([
        'journal' => fn() => State::$context->data['id'] = 2,
        'publication' => fn() => State::$rows['publications'][13]->data['submissionId'] = 99,
        'proof-owner' => fn() => State::$rows['files'][30]->data['submissionId'] = 99,
        'proof-galley' => fn() => State::$rows['files'][30]->data['assocId'] = 99,
        'proof-stage' => fn() => State::$rows['files'][30]->data['fileStage'] = 99,
        'dependent-owner' => fn() => State::$rows['files'][31]->data['submissionId'] = 99,
        'dependent-proof' => fn() => State::$rows['files'][31]->data['assocId'] = 99,
        'dependent-stage' => fn() => State::$rows['files'][31]->data['fileStage'] = 99,
        'dependent-association' => fn() => State::$rows['files'][31]->data['assocType'] = 99,
        'tampered-image-name' => fn() => State::$rows['files'][31]->data['name']['hu'] = 'renamed.svg',
        'tampered-svg' => fn() => State::$stored[2]['bytes'] = '<svg/>',
        'tampered-proof' => fn() => State::$stored[1]['bytes'] .= ' ',
        'oversized-svg' => fn() => State::$stored[2]['size'] = 4194305,
        'changed-size-after-check' => fn() => State::$stored[2]['size'] = 1,
        'wrong-extension' => fn() => State::$stored[2]['path'] = 'image.png',
        'missing-file' => function () { unset(State::$stored[2]); },
        'unreferenced' => function () {
            $xml = '<article/>';
            State::$stored[1]['bytes'] = $xml;
            State::$rows['files'][30]->data['name']['hu'] = 'omi-jats-' . hash('sha256', $xml) . '.xml';
        },
        'foreign-proof-reference' => function () {
            $xml = str_replace('/12/13/', '/12/99/', State::$stored[1]['bytes']);
            State::$stored[1]['bytes'] = $xml;
            State::$rows['files'][30]->data['name']['hu'] = 'omi-jats-' . hash('sha256', $xml) . '.xml';
        },
    ] as $name => $change) {
        State::reset(); $change();
        ob_start();
        try { $plugin->downloadJatsImage('ArticleHandler::download', [State::$article, State::$galley, 31]); throw new LogicException('Rejected download leaked: ' . $name); }
        catch (HttpException $error) { if ($error->getCode() !== 404) throw $error; }
        $output = ob_get_clean();
        if ($output !== '' || State::$headers) throw new LogicException('Data or headers escaped rejected download: ' . $name);
        if ($name === 'oversized-svg' && State::$reads !== 0) throw new LogicException('Oversized storage was read before bounding');
        $count++;
    }
    // Correct hash of hostile bytes is insufficient; every stored SVG is revalidated.
    State::reset('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" onload="alert(1)"/>');
    try { $plugin->downloadJatsImage('', [State::$article, State::$galley, 31]); throw new LogicException('Unsafe stored SVG served'); }
    catch (HttpException $error) { if ($error->getCode() !== 404) throw $error; }
    $count++;
    State::reset();
    if ($plugin->downloadJatsImage('', [State::$article, State::$galley, 30]) || State::$reads !== 0) throw new LogicException('Original JATS download intercepted');
    $count++;
    State::$galley->data['urlPath'] = 'manual-galley';
    if ($plugin->downloadJatsImage('', [State::$article, State::$galley, 31])) throw new LogicException('Unrelated download intercepted');
    $count++;
    State::reset(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'), 'png');
    if ($plugin->downloadJatsImage('', [State::$article, State::$galley, 31]) || State::$headers) throw new LogicException('Verified raster download was changed');
    $count++;
    State::reset();
    $redirect = $handler->jatsImage(['12', '13', State::$digest], State::$request);
    if ($redirect !== ['article', 'download', ['12', 'version', '13', '5', '31']] || State::$reads !== 0) throw new LogicException('Image endpoint bypassed native OJS download authorization');
    $count++;
    foreach ([
        'anonymous-draft' => function () { State::$rows['publications'][13]->data['status'] = 1; },
        'no-preview' => function () { State::$rows['publications'][13]->data['status'] = 1; State::$user = new Record(['id' => 8]); },
        'wrong-context' => fn() => State::$context->data['id'] = 99,
        'wrong-publication' => fn() => State::$rows['publications'][13]->data['submissionId'] = 99,
        'replaced-dependent-proof' => fn() => State::$rows['files'][31]->data['assocId'] = 29,
    ] as $name => $change) {
        State::reset(); $change();
        try { $handler->jatsImage(['12', '13', State::$digest], State::$request); throw new LogicException('Image endpoint exposed ' . $name); }
        catch (HttpException $error) { if ($error->getCode() !== 404) throw $error; }
        $count++;
    }
    State::reset(); State::$rows['publications'][13]->data['status'] = 1;
    State::$user = new Record(['id' => 8]); State::$preview = true;
    if (!$handler->jatsImage(['12', '13', State::$digest], State::$request)) throw new LogicException('Allowed preview could not reach native authorization');
    $count++;
    echo "JATS native download, integrity, exact proof and access: {$count} checks passed.\n";
}
