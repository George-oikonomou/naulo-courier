<?php

spl_autoload_register(function (string $class) {
    if (is_file($file = __DIR__."/$class.php")) {
        require $file;
    }
});
