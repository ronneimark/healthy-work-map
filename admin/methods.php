<?php
/* The team view of the Methods and sources page.
 * The page's text lives in admin/private/methods.html. Parts marked <!--team--> ... <!--/team--> describe the licensed
 * data (Data Axle, Mergent) and other team-only information; parts marked <!--public--> ... <!--/public--> are the
 * wording visitors see in their place. methodology.html is the public version (team parts left out, so they never
 * reach a visitor's browser); for anyone signed in, it asks this page for the full version and shows that instead.
 */
define('GL_ADMIN', 1);
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-LiteSpeed-Cache-Control: no-cache');
header('Vary: Cookie');
if (!current_user()) { http_response_code(403); exit; }
$t = (string) @file_get_contents(PRIVATE_DIR . 'methods.html');
$k = strpos($t, '<div class="m-wrap">');
if ($k === false) { http_response_code(404); exit; }
$t = substr($t, $k);
$t = preg_replace('/<!--public-->.*?<!--\/public-->/s', '', $t);
echo str_replace(['<!--team-->', '<!--/team-->'], '', $t);
