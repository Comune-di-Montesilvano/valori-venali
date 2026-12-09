<?php
// Solo funzioni pure: niente config.php/DB, i test non hanno bisogno di MariaDB.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/includes/calcolo.php';
require __DIR__ . '/../src/includes/omi_csv.php';
require __DIR__ . '/../src/includes/peep.php';
require __DIR__ . '/../src/includes/peep_admin.php';
require __DIR__ . '/../src/includes/upload_chunk.php';
