<?php

// Document root of the container image: nothing else of the application is below it, so the code,
// projects/, logs/ and cache/ cannot be reached by address (see docker/apache-site.conf).
// The working directory stays the application folder, as when index.php is served directly.
chdir(dirname(__DIR__));
require dirname(__DIR__) . '/index.php';
