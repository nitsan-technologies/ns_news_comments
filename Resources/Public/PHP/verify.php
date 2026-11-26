<?php

/**
 * @deprecated Captcha is validated server-side in CommentController::createAction only.
 */
http_response_code(410);
header('Content-Type: text/plain; charset=utf-8');
echo 'Gone';
exit;
