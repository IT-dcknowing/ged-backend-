<?php

/*
| Traitements en arrière-plan des documents (étape 3, décisions T1 à T6 du 01/12/2026).
|
| Chaque outil est facultatif : absent ou désactivé, l'application fonctionne (fichier « Non
| analysé », pas d'OCR, pas d'aperçu des fichiers Office). Aucun fichier en clair n'est écrit sur
| le disque : l'antivirus et l'OCR des images travaillent en flux ; LibreOffice et la conversion des
| PDF scannés en images n'utilisent que le dossier en mémoire vive (memory_tmp), sinon ils sont
| désactivés.
*/

return [

    // Antivirus ClamAV (démon clamd, commande INSTREAM) : tcp://127.0.0.1:3310 ou unix:///var/run/clamav/clamd.ctl
    'clamav' => [
        'enabled' => (bool) env('GED_CLAMAV_ENABLED', false),
        // Antivirus obligatoire : un fichier « non analysé » (ClamAV indisponible au dépôt) n'est
        // ni affiché ni téléchargé avant sa réanalyse. Par défaut : obligatoire dès que ClamAV est activé.
        'required' => (bool) env('GED_CLAMAV_REQUIRED', env('GED_CLAMAV_ENABLED', false)),
        'socket' => env('GED_CLAMAV_SOCKET', 'tcp://127.0.0.1:3310'),
        'timeout' => (int) env('GED_CLAMAV_TIMEOUT', 30),
    ],

    // OCR Tesseract : chemin de l'exécutable (vide : OCR désactivé), langues installées.
    'tesseract' => [
        'binary' => env('GED_TESSERACT_BINARY'),
        'languages' => env('GED_TESSERACT_LANGUAGES', 'fra+eng'),
        'timeout' => (int) env('GED_TESSERACT_TIMEOUT', 120),
    ],

    // Conversion des pages d'un PDF scanné en images avant OCR (poppler pdftoppm), via memory_tmp.
    'pdftoppm' => [
        'binary' => env('GED_PDFTOPPM_BINARY'),
        'max_pages' => (int) env('GED_OCR_MAX_PAGES', 10),
        // Plus grand côté d'une page rendue, en pixels (environ 200 dpi pour une page A4).
        'scale_to' => (int) env('GED_OCR_PAGE_PIXELS', 2400),
    ],

    // Conversion Office vers PDF (LibreOffice sans interface), via memory_tmp.
    'libreoffice' => [
        'binary' => env('GED_LIBREOFFICE_BINARY'),
        'timeout' => (int) env('GED_LIBREOFFICE_TIMEOUT', 180),
    ],

    /*
    | Dossier temporaire en MÉMOIRE VIVE (tmpfs Linux, ex. /dev/shm/ged). Vérifié au démarrage de
    | chaque traitement (type de système de fichiers lu dans /proc/mounts). memory_tmp_trusted ne se
    | met à true que si le dossier est réellement en mémoire sur un système sans /proc/mounts.
    */
    'memory_tmp' => env('GED_MEMORY_TMP'),
    'memory_tmp_trusted' => (bool) env('GED_MEMORY_TMP_TRUSTED', false),

    // Texte extrait : taille maximale conservée et nombre maximal de mots indexés par document.
    'max_text_bytes' => (int) env('GED_MAX_TEXT_BYTES', 2 * 1024 * 1024),
    'max_tokens' => (int) env('GED_MAX_TOKENS', 20000),
    // Débuts de mots indexés (recherche partielle « fact » → « facture », série 2, point 20).
    'max_prefix_tokens' => (int) env('GED_MAX_PREFIX_TOKENS', 60000),

    // Hébergement sans processus permanent (cPanel) : file vidée chaque minute par le planificateur.
    'queue_via_scheduler' => (bool) env('GED_QUEUE_VIA_SCHEDULER', false),

    // Taille maximale d'un fichier lu en mémoire pour l'extraction de texte (PDF, texte).
    'max_parse_bytes' => (int) env('GED_MAX_PARSE_BYTES', 50 * 1024 * 1024),

    // Garde-fous contre les fichiers piégés (audit de sécurité du 09/12/2026) : mémoire maximale
    // pour décompresser les flux d'un PDF, plus grand côté et nombre maximal de
    // pixels d'une image confiée à l'OCR.
    'pdf_decode_memory_limit' => (int) env('GED_PDF_DECODE_MEMORY_LIMIT', 64 * 1024 * 1024),
    'max_image_side' => (int) env('GED_MAX_IMAGE_SIDE', 10000),
    'max_image_pixels' => (int) env('GED_MAX_IMAGE_PIXELS', 80_000_000),
];
