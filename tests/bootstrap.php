<?php

require dirname(__DIR__) . '/vendor/autoload.php';

// Commands search parent directories for a store. Leave the checkout so that tests never
// find, and never change, a real store that contains it.
chdir(sys_get_temp_dir());
