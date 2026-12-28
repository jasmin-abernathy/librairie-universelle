<?php
declare(strict_types=1);

/** Mandatory editorial charter acceptance for author submissions. */
final class PublicationCharter
{
    public static function requireAcceptance(array $input): void
    {
        if (($input['publication_charter_confirmed'] ?? null) !== '1') {
            throw new InvalidArgumentException('Veuillez lire et accepter la charte de publication avant d’envoyer votre fiche.');
        }
    }
}
