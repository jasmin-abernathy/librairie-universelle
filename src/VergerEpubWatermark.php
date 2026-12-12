<?php

declare(strict_types=1);

/** Verger de l'Utile™ — EPUB watermark, not encryption or access control. */
final class VergerEpubWatermark
{
    public const MAX_FILE_BYTES = 52_428_800;
    private const MAX_INFLATED_BYTES = 209_715_200;
    private const MAX_XML_BYTES = 8_388_608;
    private const MAX_TEXT_BYTES = 33_554_432;
    private const MAX_ENTRIES = 4096;
    private const OPF = 'http://www.idpf.org/2007/opf';
    private const DC = 'http://purl.org/dc/elements/1.1/';
    private const XHTML = 'http://www.w3.org/1999/xhtml';
    private const CONTAINER = 'urn:oasis:names:tc:opendocument:xmlns:container';
    private const URN = 'urn:verger:drm-sociale:v1:';
    private const META = 'verger-social-drm';
    private const COMMENT = 'Verger social DRM: ';
    private const NOTICE_ID = 'verger-social-drm-copy';

    public static function newCode(): string
    {
        return 'VLU1-' . bin2hex(random_bytes(20));
    }

    public static function validCode(string $code): bool
    {
        return preg_match('/\AVLU1-[a-f0-9]{40}\z/D', $code) === 1;
    }

    /** @return array{codes:list<string>,fingerprint:string,sha256:string,documents:int,fixed_layout:bool} */
    public static function inspect(string $path): array
    {
        $zip = self::open($path);
        try {
            $publication = self::publication($zip);
            $codes = self::packageCodes($publication['opf']);
            $textBytes = 0;
            foreach ($publication['xhtml'] as $name) {
                $doc = self::contentDocument($zip, $name, $textBytes);
                array_push($codes, ...self::contentCodes($doc));
            }
            sort($codes, SORT_STRING);
            return [
                'codes' => array_values(array_unique($codes)),
                'fingerprint' => self::fingerprint($zip),
                'sha256' => self::fileHash($path),
                'documents' => count($publication['xhtml']),
                'fixed_layout' => $publication['fixed_layout'],
            ];
        } finally {
            $zip->close();
        }
    }

    /** Writes only to a privately created empty file. Never overwrites the EPUB source. */
    public static function mark(string $source, string $destination, string $code, bool $visible = false): array
    {
        if (!self::validCode($code)) throw new InvalidArgumentException('Identifiant de copie invalide.');
        if (!is_file($destination) || is_link($destination) || filesize($destination) !== 0
            || realpath($source) === realpath($destination)) {
            throw new RuntimeException('Destination temporaire invalide.');
        }
        $scan = self::inspect($source);
        if ($scan['codes'] !== []) throw new DomainException('Cet EPUB contient déjà un marquage Verger. Utilisez le fichier original non marqué.');
        if ($visible && $scan['fixed_layout']) {
            throw new DomainException('Mise en page fixe : le marquage discret est possible, mais pas l’ajout d’une mention dans le texte.');
        }
        if (!copy($source, $destination)) throw new RuntimeException('Impossible de créer la copie temporaire.');
        chmod($destination, 0600);
        clearstatcache(true, $destination);
        $zip = self::open($destination, false);
        try {
            $publication = self::publication($zip);
            $opf = $publication['opf'];
            $xp = self::opfXPath($opf);
            $metadata = $xp->query('/p:package/p:metadata')->item(0);
            // Additional identifier, never replace the publication's unique identifier/ISBN.
            $identifier = $opf->createElementNS(self::DC, 'dc:identifier');
            $identifier->appendChild($opf->createTextNode(self::URN . $code));
            $metadata->appendChild($identifier);
            $xml = $opf->saveXML();
            if ($xml === false) throw new RuntimeException('Métadonnées EPUB non enregistrées.');
            self::replace($zip, $publication['opf_path'], $xml);
            $textBytes = 0;
            foreach ($publication['xhtml'] as $name) {
                $doc = self::contentDocument($zip, $name, $textBytes);
                $head = $doc->getElementsByTagNameNS(self::XHTML, 'head')->item(0);
                $meta = $doc->createElementNS(self::XHTML, 'meta');
                $meta->setAttribute('name', self::META);
                $meta->setAttribute('content', $code);
                $head->appendChild($meta);
                $body = $doc->getElementsByTagNameNS(self::XHTML, 'body')->item(0);
                $body->appendChild($doc->createComment(self::COMMENT . $code));
                if ($visible && $name === $publication['last_linear']) {
                    $notice = $doc->createElementNS(self::XHTML, 'p');
                    $notice->setAttribute('id', self::NOTICE_ID);
                    $notice->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:lang', 'fr');
                    $notice->appendChild($doc->createTextNode("Exemplaire identifié par la DRM sociale Verger de l’Utile™ — " . $code . '. Merci de respecter les droits de l’auteur.'));
                    $body->appendChild($notice);
                }
                $xml = $doc->saveXML();
                if ($xml === false) throw new RuntimeException('Document EPUB non enregistré.');
                self::replace($zip, $name, $xml);
            }
            if (!$zip->close()) throw new RuntimeException('Impossible de finaliser l’EPUB.');
        } catch (Throwable $error) {
            // Avoid committing partial modifications. No marked file may be delivered on failure.
            try { $zip->unchangeAll(); $zip->close(); } catch (Throwable) {}
            throw $error;
        }
        clearstatcache(true, $destination);
        $check = self::inspect($destination);
        if ($check['codes'] !== [$code] || $check['documents'] !== $scan['documents']) {
            throw new RuntimeException('La vérification du marquage final a échoué.');
        }
        return $check;
    }

    private static function open(string $path, bool $readOnly = true): ZipArchive
    {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            throw new RuntimeException('Les extensions ZIP et DOM sont nécessaires.');
        }
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size < 22 || $size > self::MAX_FILE_BYTES) {
            throw new DomainException('EPUB absent, invalide ou supérieur à 50 Mio.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS | ($readOnly ? ZipArchive::RDONLY : 0)) !== true) {
            throw new DomainException('Le fichier n’est pas une archive EPUB lisible.');
        }
        try {
            if ($zip->numFiles < 3 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new DomainException('Nombre de ressources EPUB non pris en charge.');
            }
            $names = []; $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) throw new DomainException('Archive EPUB incomplète.');
                $name = (string)$stat['name'];
                $canonical = rtrim($name, '/');
                if ($canonical === '' || strlen($name) > 1024 || str_starts_with($name, '/')
                    || preg_match('~[\\x00-\\x1f\\x7f\\\\\\\\:]~', $name)
                    || preg_match('~(?:^|/)\\.{1,2}(?:/|$)|//~', $name)
                    || isset($names[$canonical])) {
                    throw new DomainException('Chemin de ressource EPUB ambigu ou interdit.');
                }
                $names[$canonical] = true;
                $opsys = 0; $attributes = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                    $kind = ($attributes >> 16) & 0170000;
                    if (!in_array($kind, [0, 0040000, 0100000], true)) throw new DomainException('Ressource ZIP spéciale ou lien symbolique interdit.');
                }
                if (!in_array($stat['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
                    || (int)($stat['encryption_method'] ?? 0) !== 0) {
                    throw new DomainException('Archive chiffrée ou compression non compatible EPUB.');
                }
                $total += (int)$stat['size'];
                if ($total > self::MAX_INFLATED_BYTES) throw new DomainException('Archive EPUB trop volumineuse après décompression.');
            }
            $first = $zip->statIndex(0);
            if ($first['name'] !== 'mimetype' || $first['comp_method'] !== ZipArchive::CM_STORE
                || $first['size'] !== 20 || $zip->getFromIndex(0) !== 'application/epub+zip') {
                throw new DomainException('Le fichier mimetype EPUB doit être en première position et non compressé.');
            }
            if ($zip->locateName('META-INF/signatures.xml') !== false || $zip->locateName('META-INF/rights.xml') !== false) {
                throw new DomainException('Les EPUB signés ou protégés par une autre DRM ne sont pas modifiés.');
            }
            return $zip;
        } catch (Throwable $e) {
            $zip->close();
            throw $e;
        }
    }

    private static function xml(ZipArchive $zip, string $name, bool $allowDoctype = false, ?int &$budget = null): DOMDocument
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] < 1 || $stat['size'] > self::MAX_XML_BYTES) {
            throw new DomainException('Document XML EPUB manquant ou trop volumineux.');
        }
        if ($budget !== null) {
            $budget += (int)$stat['size'];
            if ($budget > self::MAX_TEXT_BYTES) throw new DomainException('Volume de texte EPUB trop important.');
        }
        $content = $zip->getFromName($name);
        if (!is_string($content) || strlen($content) !== $stat['size']) throw new DomainException('Ressource EPUB illisible.');
        $doc = new DOMDocument();
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->preserveWhiteSpace = true;
        $previous = libxml_use_internal_errors(true);
        try {
            $options = LIBXML_NONET | LIBXML_COMPACT;
            if (defined('LIBXML_NO_XXE')) $options |= LIBXML_NO_XXE;
            if (!$doc->loadXML($content, $options) || $doc->documentElement === null) {
                throw new DomainException('XML EPUB invalide ou utilisant des entités externes non prises en charge.');
            }
            if ($doc->doctype !== null && (!$allowDoctype || trim((string)$doc->doctype->internalSubset) !== '')) {
                throw new DomainException('Déclaration DTD interne ou externe non prise en charge dans ce document EPUB.');
            }
            return $doc;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function path(string $base, string $href): string
    {
        if ($href === '' || str_contains($href, '?') || str_contains($href, '#') || str_starts_with($href, '/')) {
            throw new DomainException('Référence EPUB non locale ou ambiguë.');
        }
        $href = rawurldecode($href);
        if ($href === '' || str_starts_with($href, '/') || preg_match('~[\\x00-\\x1f\\x7f\\\\\\\\:]~', $href)) throw new DomainException('Référence EPUB non locale.');
        $parts = $base === '' ? [] : explode('/', $base);
        foreach (explode('/', $href) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') {
                if ($parts === []) throw new DomainException('Référence EPUB hors archive.');
                array_pop($parts);
            } else $parts[] = $part;
        }
        if ($parts === []) throw new DomainException('Référence EPUB vide.');
        return implode('/', $parts);
    }

    private static function opfXPath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('p', self::OPF);
        $xp->registerNamespace('dc', self::DC);
        return $xp;
    }

    /** Resolve exactly one package and its local XHTML resources. */
    private static function publication(ZipArchive $zip): array
    {
        $container = self::xml($zip, 'META-INF/container.xml');
        $xp = new DOMXPath($container);
        $xp->registerNamespace('c', self::CONTAINER);
        $files = $xp->query('/c:container/c:rootfiles/c:rootfile');
        if ($files->length !== 1) throw new DomainException('Seuls les EPUB avec une édition interne unique sont pris en charge.');
        $opfPath = self::path('', $files->item(0)->getAttribute('full-path'));
        if ($files->item(0)->getAttribute('media-type') !== 'application/oebps-package+xml') throw new DomainException('Package EPUB invalide.');
        $opf = self::xml($zip, $opfPath);
        $xp = self::opfXPath($opf);
        $package = $xp->query('/p:package')->item(0);
        if (!$package instanceof DOMElement || !preg_match('/\A[23]\.\d+\z/', $package->getAttribute('version'))
            || $xp->query('/p:package/p:metadata')->length !== 1 || $xp->query('/p:package/p:manifest')->length !== 1
            || $xp->query('/p:package/p:spine')->length !== 1 || $xp->query('//*[@xml:base]')->length !== 0) {
            throw new DomainException('Package EPUB 2 ou 3 non pris en charge.');
        }
        $unique = $package->getAttribute('unique-identifier');
        $identifiers = $xp->query('/p:package/p:metadata/dc:identifier');
        $found = 0;
        foreach ($identifiers as $identifier) {
            if ($identifier->getAttribute('id') === $unique && trim($identifier->textContent) !== '') $found++;
        }
        if ($unique === '' || $found !== 1) throw new DomainException('Identifiant principal de publication absent ou ambigu.');
        $base = dirname($opfPath); if ($base === '.') $base = '';
        $xhtml = []; $items = []; $fonts = [];
        foreach ($xp->query('/p:package/p:manifest/p:item') as $item) {
            $id = $item->getAttribute('id'); $type = $item->getAttribute('media-type');
            if ($id === '' || array_key_exists($id, $items)) throw new DomainException('Identifiant de ressources EPUB ambigu.');
            $items[$id] = null;
            if ($type === 'application/xhtml+xml') {
                $name = self::path($base, $item->getAttribute('href'));
                if (isset($xhtml[$name])) throw new DomainException('Document XHTML déclaré plusieurs fois.');
                $xhtml[$name] = true; $items[$id] = $name;
            } elseif (in_array($type, ['font/otf','font/ttf','font/woff','font/woff2','application/vnd.ms-opentype','application/font-sfnt','application/font-woff','application/x-font-ttf','application/x-font-opentype'], true)) {
                $fonts[self::path($base, $item->getAttribute('href'))] = true;
            }
        }
        if ($xhtml === []) throw new DomainException('Aucun document XHTML à marquer.');
        $last = null; $fixed = $zip->locateName('META-INF/com.apple.ibooks.display-options.xml') !== false;
        foreach ($xp->query('/p:package/p:metadata/p:meta[@name="fixed-layout"]') as $legacy) {
            if (strtolower(trim($legacy->getAttribute('content'))) === 'true') $fixed = true;
        }
        foreach ($xp->query('/p:package/p:metadata/p:meta[@property="rendition:layout"]') as $meta) {
            if (trim($meta->textContent) === 'pre-paginated') $fixed = true;
        }
        foreach ($xp->query('/p:package/p:spine/p:itemref') as $ref) {
            $id = $ref->getAttribute('idref');
            if (!array_key_exists($id, $items)) throw new DomainException('Ordre de lecture EPUB invalide.');
            if (str_contains($ref->getAttribute('properties'), 'rendition:layout-pre-paginated')) $fixed = true;
            if ($ref->getAttribute('linear') !== 'no' && $items[$id] !== null) $last = $items[$id];
        }
        if ($last === null) throw new DomainException('Aucun contenu XHTML dans l’ordre de lecture principal.');
        self::allowedEncryption($zip, $fonts);
        return ['opf'=>$opf, 'opf_path'=>$opfPath, 'xhtml'=>array_keys($xhtml), 'last_linear'=>$last, 'fixed_layout'=>$fixed];
    }

    /** Font obfuscation is not a reader DRM; never modify font bytes or the unique identifier. */
    private static function allowedEncryption(ZipArchive $zip, array $fonts): void
    {
        if ($zip->locateName('META-INF/encryption.xml') === false) return;
        $doc = self::xml($zip, 'META-INF/encryption.xml');
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('enc', 'http://www.w3.org/2001/04/xmlenc#');
        $entries = $xp->query('//enc:EncryptedData');
        if ($entries->length === 0) throw new DomainException('Déclaration de chiffrement EPUB inconnue.');
        foreach ($entries as $entry) {
            $algorithms = $xp->query('./enc:EncryptionMethod', $entry);
            $refs = $xp->query('./enc:CipherData/enc:CipherReference', $entry);
            if ($algorithms->length !== 1 || $refs->length !== 1
                || !in_array($algorithms->item(0)->getAttribute('Algorithm'), ['http://www.idpf.org/2008/embedding','http://ns.adobe.com/pdf/enc#RC'], true)
                || !isset($fonts[self::path('', $refs->item(0)->getAttribute('URI'))])) {
                throw new DomainException('Cet EPUB contient une autre protection ou un chiffrement non pris en charge.');
            }
        }
    }

    private static function contentDocument(ZipArchive $zip, string $name, int &$budget): DOMDocument
    {
        $doc = self::xml($zip, $name, true, $budget);
        if ($doc->documentElement->namespaceURI !== self::XHTML || $doc->documentElement->localName !== 'html'
            || $doc->getElementsByTagNameNS(self::XHTML, 'head')->length !== 1
            || $doc->getElementsByTagNameNS(self::XHTML, 'body')->length !== 1) {
            throw new DomainException('Un document XHTML du livre n’est pas conforme.');
        }
        return $doc;
    }

    private static function readCode(string $raw): string
    {
        $code = trim($raw);
        if (!self::validCode($code)) throw new DomainException('Un marqueur Verger est incomplet ou invalide.');
        return $code;
    }

    private static function packageCodes(DOMDocument $doc): array
    {
        $codes = [];
        foreach (self::opfXPath($doc)->query('/p:package/p:metadata/dc:identifier') as $identifier) {
            $value = trim($identifier->textContent);
            if (str_starts_with($value, self::URN)) $codes[] = self::readCode(substr($value, strlen(self::URN)));
        }
        return $codes;
    }

    private static function contentCodes(DOMDocument $doc): array
    {
        $codes = [];
        foreach ($doc->getElementsByTagNameNS(self::XHTML, 'meta') as $meta) {
            if ($meta->getAttribute('name') === self::META) $codes[] = self::readCode($meta->getAttribute('content'));
        }
        $xp = new DOMXPath($doc);
        foreach ($xp->query('//comment()') as $comment) {
            $value = trim($comment->nodeValue);
            if (str_starts_with($value, self::COMMENT)) $codes[] = self::readCode(substr($value, strlen(self::COMMENT)));
        }
        foreach ($xp->query('//*[@id="'.self::NOTICE_ID.'"]') as $notice) {
            if (!preg_match('/\bVLU1-[a-f0-9]{40}\b/', $notice->textContent, $matches)) {
                throw new DomainException('Une mention Verger est incomplète.');
            }
            $codes[] = self::readCode($matches[0]);
        }
        return $codes;
    }

    private static function replace(ZipArchive $zip, string $name, string $content): void
    {
        $stat = $zip->statName($name);
        if ($stat === false || strlen($content) > self::MAX_XML_BYTES || !$zip->addFromString($name, $content)
            || !$zip->setCompressionName($name, $stat['comp_method']) || !$zip->setMtimeName($name, $stat['mtime'])) {
            throw new RuntimeException('Impossible de modifier une ressource EPUB.');
        }
    }

    /** Stable across ZIP compression, archive order and timestamps; all resource bytes count. */
    private static function fingerprint(ZipArchive $zip): string
    {
        $names = [];
        for ($i=0; $i<$zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!str_ends_with($name, '/')) $names[] = $name;
        }
        sort($names, SORT_STRING);
        $hash = hash_init('sha256');
        hash_update($hash, "Verger EPUB fingerprint v1\0");
        foreach ($names as $name) {
            $stat = $zip->statName($name);
            $stream = $zip->getStream($name);
            if ($stream === false) throw new DomainException('Ressource EPUB illisible.');
            try {
                hash_update($hash, pack('N', strlen($name)) . $name . pack('N', (int)$stat['size']));
                $count = hash_update_stream($hash, $stream, (int)$stat['size']+1);
                if ($count !== $stat['size']) throw new DomainException('Ressource EPUB tronquée.');
            } finally { fclose($stream); }
        }
        return hash_final($hash);
    }

    private static function fileHash(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) throw new RuntimeException('Impossible de calculer l’empreinte du fichier.');
        return $hash;
    }
}
