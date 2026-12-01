<?php

// Integration tests boot a real Craft project that has Rocket installed, such as a local
// sandbox: CRAFT_PROJECT_PATH=/var/www/html composer test-integration
//
// The project's autoloader is registered last, so its copy of Craft and Rocket wins over
// this repo's vendor folder.
$project = getenv('CRAFT_PROJECT_PATH');
if (!$project || !is_file($project . '/bootstrap.php')) {
    fwrite(STDERR, "Set CRAFT_PROJECT_PATH to a Craft project with Rocket installed.\n");
    exit(1);
}

require $project . '/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
