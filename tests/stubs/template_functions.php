<?php
/**
 * ownCloud's template helper p(): print, HTML-escaped. Needed to render the
 * app's templates in tests.
 */
if (!function_exists('p')) {
    function p($string) {
        print(htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8'));
    }
}
