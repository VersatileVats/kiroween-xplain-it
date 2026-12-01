<?php
require __DIR__ . '/../api/lib/validation.php';
var_dump(normalize_query("\0 a"), normalize_query(normalize_query("\0 a")));
