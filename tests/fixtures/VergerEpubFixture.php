<?php
declare(strict_types=1);

/** Synthetic publications only, never a real book or order. */
function vergerFixture(string $path, bool $epub2 = false, bool $fixed = false, array $overrides = []): void
{
    $ns = 'http://www.w3.org/1999/xhtml';
    $container = '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OPS/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>';
    $package = '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" xmlns:dc="http://purl.org/dc/elements/1.1/" unique-identifier="pub-id" version="'.($epub2?'2.0':'3.0').'">';
    $package .= '<metadata><dc:title>Fixture EPUB Verger</dc:title><dc:identifier id="pub-id">urn:uuid:ed1447d3-d8fd-4a7c-b0c0-cf715ab36a05</dc:identifier><dc:language>fr</dc:language>';
    if (!$epub2) $package .= '<meta property="dcterms:modified">2026-12-12T00:00:00Z</meta>';
    if ($fixed) $package .= '<meta property="rendition:layout">pre-paginated</meta>';
    $package .= '</metadata><manifest><item id="one" href="chapter%20one.xhtml" media-type="application/xhtml+xml"/><item id="two" href="two.xhtml" media-type="application/xhtml+xml"/><item id="style" href="style.css" media-type="text/css"/>';
    $package .= $epub2?'<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>':'<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>';
    $package .= '</manifest><spine'.($epub2?' toc="ncx"':'').'><itemref idref="one"/><itemref idref="two"/></spine></package>';
    $head = '<head><title>Chapitre</title><link rel="stylesheet" href="style.css" type="text/css"/></head>';
    $doctype = $epub2?'<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">':'';
    $files = [
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>$container,
        'OPS/package.opf'=>$package,
        'OPS/chapter one.xhtml'=>'<?xml version="1.0" encoding="UTF-8"?>'.$doctype.'<html xmlns="'.$ns.'">'.$head.'<body><h1>Un chapitre</h1><p>Le texte et ses accents : é à œ.</p></body></html>',
        'OPS/two.xhtml'=>'<?xml version="1.0" encoding="UTF-8"?>'.$doctype.'<html xmlns="'.$ns.'">'.$head.'<body><h1>Second chapitre</h1><p>Texte intact.</p></body></html>',
        'OPS/style.css'=>'body {font-family: serif;}',
    ];
    if ($epub2) $files['OPS/toc.ncx']='<?xml version="1.0"?><ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><head><meta name="dtb:uid" content="urn:uuid:ed1447d3-d8fd-4a7c-b0c0-cf715ab36a05"/><meta name="dtb:depth" content="1"/><meta name="dtb:totalPageCount" content="0"/><meta name="dtb:maxPageNumber" content="0"/></head><docTitle><text>Fixture EPUB Verger</text></docTitle><navMap><navPoint id="n1" playOrder="1"><navLabel><text>Un chapitre</text></navLabel><content src="chapter%20one.xhtml"/></navPoint><navPoint id="n2" playOrder="2"><navLabel><text>Second chapitre</text></navLabel><content src="two.xhtml"/></navPoint></navMap></ncx>';
    else $files['OPS/nav.xhtml']='<?xml version="1.0"?><html xmlns="'.$ns.'" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Sommaire</title></head><body><nav epub:type="toc"><h1>Sommaire</h1><ol><li><a href="chapter%20one.xhtml">Un chapitre</a></li><li><a href="two.xhtml">Second chapitre</a></li></ol></nav></body></html>';
    $files = array_replace($files, $overrides);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE|ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Fixture ZIP non créée.');
    foreach ($files as $name=>$bytes) {
        if ($bytes === null) continue;
        if (!$zip->addFromString($name,$bytes)) throw new RuntimeException('Fixture ZIP incomplète.');
        $zip->setCompressionName($name,$name==='mimetype'?ZipArchive::CM_STORE:ZipArchive::CM_DEFLATE);
        $zip->setMtimeName($name,1760000000);
    }
    if (!$zip->close()) throw new RuntimeException('Fixture ZIP non fermée.');
}
