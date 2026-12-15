<?php

// Fallback front controller when mod_rewrite is unavailable.
// Apache normally rewrites to public/index.php via .htaccess.
require __DIR__.'/public/index.php';
