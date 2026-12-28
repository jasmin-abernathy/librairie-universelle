<?php

declare(strict_types=1);

$config = require __DIR__ . '/discovery-bootstrap.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Search.php';
require_once __DIR__ . '/WorkCatalog.php';
require_once __DIR__ . '/CatalogSource.php';
require_once __DIR__ . '/BnfSruSource.php';
require_once __DIR__ . '/CatalogImporter.php';
require_once __DIR__ . '/GallicaImporter.php';
require_once __DIR__ . '/Isbn.php';
require_once __DIR__ . '/OfferSource.php';
require_once __DIR__ . '/OfferImporter.php';
require_once __DIR__ . '/DistributionLinks.php';
require_once __DIR__ . '/MoselleAvailabilityClient.php';
require_once __DIR__ . '/Csrf.php';
require_once __DIR__ . '/UploadValidator.php';
require_once __DIR__ . '/PrintSettings.php';
require_once __DIR__ . '/EpubPrintSource.php';
require_once __DIR__ . '/SelfPublishingService.php';
require_once __DIR__ . '/OfficialSiretLookup.php';
require_once __DIR__ . '/AuthorBookListings.php';
require_once __DIR__ . '/BookshopPartnerships.php';
require_once __DIR__ . '/SellerRegistrations.php';
require_once __DIR__ . '/CatalogOfferVisibility.php';
require_once __DIR__ . '/EbookStorefront.php';
require_once __DIR__ . '/FeedbackService.php';
require_once __DIR__ . '/AdminAuth.php';
require_once __DIR__ . '/AdminAccounts.php';
require_once __DIR__ . '/Interview.php';
require_once __DIR__ . '/SyncLog.php';

$pdo = Database::connect($config);
require_once __DIR__.'/SiteAccounts.php';
SiteAccounts::boot($pdo,$config);

return [$config, $pdo];
