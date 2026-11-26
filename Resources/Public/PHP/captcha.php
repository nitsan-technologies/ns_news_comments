<?php

/**
 * @deprecated Use TYPO3 eID `ns_news_comments_captcha` instead.
 * Kept only so old cached HTML does not 404; responds with Gone.
 */
http_response_code(410);
header('Content-Type: text/plain; charset=utf-8');
echo 'Gone. Captcha is served via ?eID=ns_news_comments_captcha';
exit;
