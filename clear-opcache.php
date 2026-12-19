<?php
// OPcache reset script for hosting environment
if(function_exists('opcache_reset')) {
    opcache_reset();
    echo "OPcache reset successfully\n";
} else {
    echo "OPcache not available (may need to restart PHP-FPM)\n";
}
// Clear session
if(session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
echo "Done\n";
?>