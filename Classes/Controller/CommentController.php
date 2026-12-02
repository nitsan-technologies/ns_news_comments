<?php

declare(strict_types=1);

namespace Nitsan\NsNewsComments\Controller;

/***************************************************************
 *
 *  Copyright notice
 *
 *  (c) 2024
 *
 *  All rights reserved
 *
 *  This script is part of the TYPO3 project. The TYPO3 project is
 *  free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  The GNU General Public License can be found at
 *  http://www.gnu.org/copyleft/gpl.html.
 *
 *  This script is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  This copyright notice MUST APPEAR in all copies of the script!
 ***************************************************************/

use GeorgRinger\News\Domain\Repository\NewsRepository;
use Nitsan\NsNewsComments\Domain\Model\Comment;
use Nitsan\NsNewsComments\Domain\Repository\CommentRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\VersionNumberUtility;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * CommentController
 */
class CommentController extends ActionController
{
    /**
     * commentRepository
     */
    protected ?CommentRepository $commentRepository = null;

    /**
     * @var NewsRepository
     */
    protected NewsRepository $newsRepository;

    /**
     * @var PersistenceManager
     */
    protected PersistenceManager $persistenceManager;

    protected Context $context;

    protected int $newsUid;

    protected int $pageUid;

    /**
     * @var array
     */
    protected array $typo3VersionArray = [];

    private const STORAGE_PID_HMAC_SECRET = 'ns_news_comments_storagePid';

    private const APPROVAL_HMAC_SECRET = 'ns_news_comments_approveComment';

    private const CAPTCHA_MODE_HMAC_SECRET = 'ns_news_comments_captchaMode';

    private const CSRF_HMAC_SECRET = 'ns_news_comments_csrf';

    private const CSRF_COOKIE_NAME = 'ns_news_comments_form';

    private const CAPTCHA_SESSION_NAME = 'ns_news_comments_captcha';

    private const CAPTCHA_SESSION_KEY = 'ns_news_comments_captcha_code';

    public function __construct(
        CommentRepository $commentRepository,
        PersistenceManager $persistenceManager,
        NewsRepository $newsRepository,
        Context $context
    ) {
        $this->commentRepository = $commentRepository;
        $this->persistenceManager = $persistenceManager;
        $this->newsRepository = $newsRepository;
        $this->context = $context;
    }

    /**
     * action initialize
     *
     * @return void
     */
    public function initializeAction(): void
    {
        $this->typo3VersionArray = VersionNumberUtility::convertVersionStringToArray(
            VersionNumberUtility::getCurrentTypo3Version()
        );
        $getData = $this->request->getQueryParams();
        $postData = (array)$this->request->getParsedBody();
        // Deep-merge plugin args so POST fields do not drop GET Storagepid / HMACs
        // from the form action query string used by AJAX create.
        $pluginArgs = array_merge(
            (array)($getData['tx_nsnewscomments_newscomment'] ?? []),
            (array)($postData['tx_nsnewscomments_newscomment'] ?? [])
        );
        $requestData = array_merge($getData, $postData);
        $requestData['tx_nsnewscomments_newscomment'] = $pluginArgs;
        $newsArr = $requestData['tx_news_pi1'] ?? [];
        $postedComment = is_array($pluginArgs['newComment'] ?? null) ? $pluginArgs['newComment'] : [];
        $this->newsUid = (int)($newsArr['news'] ?? $postedComment['newsuid'] ?? $pluginArgs['newsuid'] ?? 0);
        // Optional TypoScript/FlexForm pin for standalone pages without tx_news_pi1[news].
        if ($this->newsUid < 1 && !empty($this->settings['newsUid'])) {
            $this->newsUid = (int)$this->settings['newsUid'];
        }

        if ($this->typo3VersionArray['version_main'] <= 12) {
            // @extensionScannerIgnoreLine
            $this->pageUid = (int)$GLOBALS['TSFE']->id;
        } else {
            $this->pageUid = $GLOBALS['TYPO3_REQUEST']->getAttribute('frontend.page.information')->getId();
        }
        $extbaseFrameworkConfiguration = $this->configurationManager->getConfiguration(
            ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK
        );

        // Prefer HMAC-signed Storagepid from the list form (AJAX create has no plugin
        // FlexForm/pages and may already have a wrong default storagePid).
        $requestedPid = trim((string)($pluginArgs['Storagepid'] ?? ''));
        $requestedHmac = (string)($pluginArgs['storagePidHmac'] ?? '');
        if ($this->isTrustedStoragePid($requestedPid, $requestedHmac)) {
            $extbaseFrameworkConfiguration['persistence']['storagePid'] = $requestedPid;
            $this->configurationManager->setConfiguration($extbaseFrameworkConfiguration);
        } elseif (empty($extbaseFrameworkConfiguration['persistence']['storagePid'])) {
            if (!empty($this->settings['storagePid'])) {
                $storagePid = $this->settings['storagePid'];
            } else {
                $storagePid = $this->pageUid;
            }
            $extbaseFrameworkConfiguration['persistence']['storagePid'] = $storagePid;
            $this->configurationManager->setConfiguration($extbaseFrameworkConfiguration);
        }
    }

    /**
     * action list
     *
     * @return ResponseInterface
     */
    public function listAction(): ResponseInterface
    {
        $extbaseFrameworkConfiguration = $this->configurationManager->getConfiguration(
            ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK
        );

        if (empty($extbaseFrameworkConfiguration['persistence']['storagePid'])) {
            $pid = $this->pageUid;
        } else {
            $pid = $extbaseFrameworkConfiguration['persistence']['storagePid'];
        }
        $setting = $this->settings;

        if ($this->newsUid) {
            $comments = $this->commentRepository->getCommentsByNews($this->newsUid)->toArray();

            $captchaMode = $this->resolveCaptchaModeFromSettings($setting);
            if ($captchaMode === '0') {
                $this->view->assign('captcha_path', $this->buildCaptchaEidUrl());
            }

            if ((string)($setting['global'] ?? '') === '1') {
                $setting = array_merge($setting, $this->getGlobalDateTimeFormats());
            }

            $csrf = $this->issueCsrfToken();
            $approvalFlag = $this->isCommentApprovalRequired() ? '1' : '0';
            $this->view->assignMultiple([
                'comments' => $comments,
                'newsID' => $this->newsUid,
                'pageid' => $this->pageUid,
                'pid' => $pid,
                'pidHmac' => $this->hmacStoragePid((string)$pid),
                'approvalFlag' => $approvalFlag,
                'approvalHmac' => $this->hmacApprovalFlag(
                    $this->buildApprovalPayload($this->pageUid, $approvalFlag)
                ),
                'captchaMode' => $captchaMode,
                'captchaModeHmac' => $this->hmacCaptchaMode(
                    $this->buildCaptchaModePayload($this->pageUid, $captchaMode)
                ),
                'csrfToken' => $csrf['token'],
                'settings' => $setting,
            ]);

            $response = $this->htmlResponse();
            if ($csrf['setCookie'] !== '') {
                $response = $response->withAddedHeader('Set-Cookie', $csrf['setCookie']);
            }

            return $response;
        }
        $error = LocalizationUtility::translate('tx_nsnewscomments_domain_model_comment.errorMessage', 'NsNewsComments');
        $this->addFlashMessage($error, '', ContextualFeedbackSeverity::ERROR);
        return $this->htmlResponse();
    }

    /**
     * action create
     *
     * @param Comment $newComment
     *
     * @return ResponseInterface
     */
    public function createAction(Comment $newComment): ResponseInterface
    {
        $arguments = $this->request->getArguments();
        if (!$this->isValidCsrfToken((string)($arguments['csrfToken'] ?? ''))) {
            return $this->jsonResponse(json_encode(['error' => 'csrf']))->withStatus(403);
        }
        // Captcha on/off comes from HMAC-signed captchaMode (list form), never from
        // "was captcha_code posted?" — AJAX typeNum create has no FlexForm settings.
        if ($this->isCaptchaRequired($arguments)) {
            $captchaCode = (string)($arguments['captcha_code'] ?? '');
            if (!$this->isValidCaptcha($captchaCode)) {
                return $this->jsonResponse(json_encode(['error' => 'captcha']))->withStatus(400);
            }
        }

        if ($this->isTermsAcceptanceRequired() && !$newComment->getTerms()) {
            return $this->jsonResponse(json_encode([
                'error' => 'validation',
                'fields' => ['terms'],
            ]))->withStatus(400);
        }

        $postedComment = $arguments['newComment'] ?? [];
        $username = $this->trimCommentField((string)($postedComment['username'] ?? $newComment->getUsername()));
        $usermail = $this->trimCommentField((string)($postedComment['usermail'] ?? $newComment->getUsermail()));
        $description = $this->trimCommentField((string)($postedComment['description'] ?? $newComment->getDescription()));
        $fields = [];
        if ($username === '') {
            $fields[] = 'username';
        }
        if ($usermail === '') {
            $fields[] = 'usermail';
        }
        if ($this->isBlankCommentText($description)) {
            $fields[] = 'description';
        }
        if ($fields !== []) {
            return $this->jsonResponse(json_encode([
                'error' => 'validation',
                'fields' => $fields,
            ]))->withStatus(400);
        }
        $newComment->setUsername($username);
        $newComment->setUsermail($usermail);
        $newComment->setDescription($description);

        if ($this->newsUid < 1) {
            $this->newsUid = (int)$newComment->getNewsuid();
        }
        if ($this->newsUid < 1) {
            return $this->jsonResponse(json_encode(['error' => 'news']))->withStatus(400);
        }

        // Reset request-controlled internals; trusted form fields stay above.
        $newComment->setNewsuid($this->newsUid);
        $newComment->setPageid($this->pageUid);
        $newComment->setCrdate(time());
        $newComment->setParamlink('');
        $newComment->setCaptcha('');
        $newComment->setHidden(0);
        $language = $this->context->getPropertyFromAspect('language', 'id');
        $newComment->setSysLanguageUid($language);

        $parentId = (int)($arguments['parentId'] ?? 0);
        if ($parentId > 0) {
            $parentComment = $this->commentRepository->findByUid($parentId);
            if ($parentComment === null || $parentComment->getNewsuid() !== $this->newsUid) {
                return $this->jsonResponse(json_encode(['error' => 'parent']))->withStatus(400);
            }
            $parentComment->addChildcomment($newComment);
            $this->commentRepository->update($parentComment);
        }

        $needsApproval = $this->resolveCommentApprovalRequired($arguments);
        if ($needsApproval) {
            $newComment->setHidden(1);
        }

        $this->commentRepository->add($newComment);
        $this->persistenceManager->persistAll();
        $news = $this->newsRepository->findByUid($newComment->getNewsuid());

        $paramLink = $this->buildUriByUid(
            $this->pageUid,
            $news,
            ['commentid' => $newComment->getUid()]
        );
        $newComment->setParamlink($paramLink);
        $this->commentRepository->update($newComment);

        $this->persistenceManager->persistAll();
        if ($needsApproval) {
            return $this->jsonResponse(json_encode(['status' => 'pending']));
        }

        $json[$newComment->getUid()] = ['parentId' => $parentId, 'comment' => 'comment'];
        return $this->jsonResponse(json_encode($json));
    }

    /**
     * Site settings are used when the site defines them (Site Set or settings.yaml), otherwise
     * TypoScript, e.g. on TYPO3 v12. TypoScript is read directly because FlexForm values
     * override the plugin settings.
     *
     * @return array{dateFormat: string, timeFormat: string}
     */
    private function getGlobalDateTimeFormats(): array
    {
        $site = $this->request->getAttribute('site');
        $siteSettings = $site instanceof Site ? $site->getSettings() : null;
        $typoScript = $this->configurationManager->getConfiguration(ConfigurationManagerInterface::CONFIGURATION_TYPE_FULL_TYPOSCRIPT);
        $typoScriptSettings = $typoScript['plugin.']['tx_nsnewscomments.']['settings.'] ?? [];

        $formats = [];
        foreach (['dateFormat' => 'F j, Y', 'timeFormat' => 'g:i a'] as $format => $default) {
            $siteSetting = 'nsNewsComments.settings.' . $format;
            $value = $siteSettings?->has($siteSetting)
                ? $siteSettings->get($siteSetting)
                : ($typoScriptSettings[$format] ?? '');
            $formats[$format] = trim(is_scalar($value) ? (string)$value : '') ?: $default;
        }

        return $formats;
    }

    /**
     * Returns a built URI by pageUid
     *
     * @param int $uid The uid to use for building link
     * @param $news
     * @param array $arguments
     * @return string The link
     */
    private function buildUriByUid(int $uid, $news, array $arguments = []): string
    {
        $commentId = $arguments['commentid'];
        $excludeFromQueryString = [
            'tx_nsnewscomments_newscomment[action]',
            'tx_nsnewscomments_newscomment[controller]',
            'tx_nsnewscomments_newscomment',
            'type'
        ];
        $this->uriBuilder
            ->reset()
            ->setTargetPageUid($uid)
            ->setAddQueryString(true)
            ->setArgumentsToBeExcludedFromQueryString($excludeFromQueryString)
            ->setSection('comments-' . $commentId);

        if (array_key_exists('formail', $arguments)) {
            $this->uriBuilder->setArguments(['frommail' => 1]);
        }

        $uri = $this->uriBuilder->uriFor('detail', ['news' => $news], 'News', 'News', 'Pi1');
        return $this->addBaseUriIfNecessary($uri);
    }

    /**
     * TYPO3 eID entry point for captcha images (?eID=ns_news_comments_captcha).
     * Registered in ext_localconf.php — kept on this controller to avoid extra classes.
     */
    public static function processCaptchaEid(ServerRequestInterface $request): ResponseInterface
    {
        $result = self::generateCaptchaImage();
        $stream = new Stream('php://temp', 'rw');
        $stream->write($result['body']);
        $stream->rewind();

        $response = new Response($stream, 200);
        foreach ($result['headers'] as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    private function buildCaptchaEidUrl(): string
    {
        $normalizedParams = $this->request->getAttribute('normalizedParams');
        $siteUrl = $normalizedParams instanceof NormalizedParams
            ? rtrim($normalizedParams->getSiteUrl(), '/')
            : '';

        return $siteUrl . '/?eID=ns_news_comments_captcha&r=' . random_int(0, mt_getrandmax());
    }

    /**
     * @return array{body: string, headers: array<string, string>}
     */
    private static function generateCaptchaImage(
        string $textColor = '#162453',
        string $backgroundColor = '#fff',
        int $imgWidth = 120,
        int $imgHeight = 40,
        int $noiseLines = 10,
        int $noiseDots = 25
    ): array {
        $text = self::randomCaptchaCode();
        self::storeCaptchaCodeInSession($text);

        $font = GeneralUtility::getFileAbsFileName('EXT:ns_news_comments/Resources/Public/fonts/monofont.ttf');
        if ($font === '' || !is_file($font)) {
            $font = Environment::getPublicPath() . '/typo3conf/ext/ns_news_comments/Resources/Public/fonts/monofont.ttf';
        }

        $textRgb = self::hexToRgb($textColor);
        $bgRgb = self::hexToRgb($backgroundColor);
        $fontSize = (int)($imgHeight * 0.75);

        $im = imagecreatetruecolor($imgWidth, $imgHeight);
        $textAllocated = imagecolorallocate($im, $textRgb['r'], $textRgb['g'], $textRgb['b']);
        $bgAllocated = imagecolorallocate($im, $bgRgb['r'], $bgRgb['g'], $bgRgb['b']);
        imagefill($im, 0, 0, $bgAllocated);

        if ($noiseLines > 0) {
            $noiseRgb = self::hexToRgb('#162453');
            $noiseAllocated = imagecolorallocate($im, $noiseRgb['r'], $noiseRgb['g'], $noiseRgb['b']);
            for ($i = 0; $i < $noiseLines; $i++) {
                imageline(
                    $im,
                    random_int(0, $imgWidth),
                    random_int(0, $imgHeight),
                    random_int(0, $imgWidth),
                    random_int(0, $imgHeight),
                    $noiseAllocated
                );
            }
        }

        if ($noiseDots > 0) {
            for ($i = 0; $i < $noiseDots; $i++) {
                imagefilledellipse(
                    $im,
                    random_int(0, $imgWidth),
                    random_int(0, $imgHeight),
                    3,
                    3,
                    $textAllocated
                );
            }
        }

        [$x, $y] = self::imageTtfCenter($im, $text, $font, $fontSize);
        imagettftext($im, $fontSize, 0, $x, $y, $textAllocated, $font, $text);

        ob_start();
        imagejpeg($im, null, 90);
        $body = (string)ob_get_clean();
        imagedestroy($im);

        return [
            'body' => $body,
            'headers' => [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ],
        ];
    }

    private static function storeCaptchaCodeInSession(string $text): void
    {
        $previousName = session_name();
        $wasActive = session_status() === PHP_SESSION_ACTIVE;
        if ($wasActive) {
            session_write_close();
        }

        session_name(self::CAPTCHA_SESSION_NAME);
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
        ]);
        $_SESSION[self::CAPTCHA_SESSION_KEY] = $text;
        session_write_close();

        session_name($previousName);
        if ($wasActive) {
            session_start();
        }
    }

    private static function randomCaptchaCode(int $characters = 6, string $letters = '23456789bcdfghjkmnpqrstvwxyz'): string
    {
        $str = '';
        $max = strlen($letters) - 1;
        for ($i = 0; $i < $characters; $i++) {
            $str .= $letters[random_int(0, $max)];
        }

        return $str;
    }

    /**
     * @return array{r: int, g: int, b: int}
     */
    private static function hexToRgb(string $colour): array
    {
        if ($colour[0] === '#') {
            $colour = substr($colour, 1);
        }
        if (strlen($colour) === 3) {
            $colour = $colour[0] . $colour[0] . $colour[1] . $colour[1] . $colour[2] . $colour[2];
        }

        return [
            'r' => (int)hexdec(substr($colour, 0, 2)),
            'g' => (int)hexdec(substr($colour, 2, 2)),
            'b' => (int)hexdec(substr($colour, 4, 2)),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function imageTtfCenter($image, string $text, string $font, int $size, int $angle = 8): array
    {
        $xi = imagesx($image);
        $yi = imagesy($image);
        $box = imagettfbbox($size, $angle, $font, $text);
        $xr = abs(max($box[2], $box[4]));
        $yr = abs(max($box[5], $box[7]));

        return [(int)(($xi - $xr) / 2), (int)(($yi + $yr) / 2)];
    }

    /**
     * Cookie-bound CSRF token: attacker cannot read the victim cookie cross-origin,
     * so a token fetched on the attacker browser will not match the victim cookie.
     *
     * @return array{token: string, setCookie: string}
     */
    private function issueCsrfToken(): array
    {
        $cookieId = (string)($this->request->getCookieParams()[self::CSRF_COOKIE_NAME] ?? '');
        $setCookie = '';
        if ($cookieId === '' || !preg_match('/^[a-f0-9]{32}$/', $cookieId)) {
            $cookieId = bin2hex(random_bytes(16));
            $normalizedParams = $this->request->getAttribute('normalizedParams');
            $secure = $normalizedParams instanceof NormalizedParams && $normalizedParams->isHttps();
            $setCookie = sprintf(
                '%s=%s; Path=/; HttpOnly; SameSite=Lax%s',
                self::CSRF_COOKIE_NAME,
                $cookieId,
                $secure ? '; Secure' : ''
            );
        }

        return [
            'token' => $this->hmacCsrfToken($cookieId, $this->pageUid),
            'setCookie' => $setCookie,
        ];
    }

    private function isValidCsrfToken(string $submitted): bool
    {
        $submitted = trim($submitted);
        if ($submitted === '') {
            return false;
        }
        $cookieId = (string)($this->request->getCookieParams()[self::CSRF_COOKIE_NAME] ?? '');
        if ($cookieId === '' || !preg_match('/^[a-f0-9]{32}$/', $cookieId)) {
            return false;
        }

        return hash_equals($this->hmacCsrfToken($cookieId, $this->pageUid), $submitted);
    }

    private function hmacCsrfToken(string $cookieId, int $pageUid): string
    {
        $payload = $cookieId . '|' . $pageUid;
        if (class_exists(HashService::class)) {
            return GeneralUtility::makeInstance(HashService::class)->hmac($payload, self::CSRF_HMAC_SECRET);
        }

        // @extensionScannerIgnoreLine
        return GeneralUtility::hmac($payload, self::CSRF_HMAC_SECRET);
    }

    /**
     * typeNum create has no FlexForm settings. Captcha on/off is carried by an
     * HMAC-signed captchaMode from the list form — never by "is captcha_code present?"
     * and never by bare TypoScript defaults on the AJAX PAGE.
     * Unknown / invalid → fail closed (captcha required).
     *
     * @param array<string, mixed> $arguments
     */
    private function isCaptchaRequired(array $arguments): bool
    {
        $captchaMode = (string)($arguments['captchaMode'] ?? '');
        $captchaModeHmac = (string)($arguments['captchaModeHmac'] ?? '');
        if (($captchaMode === '0' || $captchaMode === '1') && $captchaModeHmac !== '') {
            $payload = $this->buildCaptchaModePayload($this->pageUid, $captchaMode);
            if ($this->isTrustedCaptchaMode($payload, $captchaModeHmac)) {
                return $captchaMode === '0';
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function isCaptchaEnabledInSettings(array $settings): bool
    {
        $disableCaptcha = $settings['captcha'] ?? '1';

        return $disableCaptcha === '0' || $disableCaptcha === '' || $disableCaptcha === 0 || $disableCaptcha === false;
    }

    /**
     * @param array<string, mixed> $setting
     */
    private function resolveCaptchaModeFromSettings(array $setting): string
    {
        return $this->isCaptchaEnabledInSettings($setting) ? '0' : '1';
    }

    private function buildCaptchaModePayload(int $pageUid, string $captchaMode): string
    {
        return $pageUid . '|' . $captchaMode;
    }

    private function isTermsAcceptanceRequired(): bool
    {
        $termsRequired = $this->settings['termsRequired'] ?? 0;

        return $termsRequired === 1 || $termsRequired === '1' || $termsRequired === true;
    }

    private function isCommentApprovalRequired(): bool
    {
        $approveComment = $this->settings['approveComment'] ?? 0;

        return $approveComment === 1 || $approveComment === '1' || $approveComment === true;
    }

    /**
     * AJAX create runs as a PAGE USER, so FlexForm from the plugin is not in $this->settings.
     * listAction signs pageUid|flag; matching HMAC is authoritative.
     * Missing/invalid HMAC → fail closed (require approval).
     *
     * @param array<string, mixed> $arguments
     */
    private function resolveCommentApprovalRequired(array $arguments): bool
    {
        $posted = ((string)($arguments['approval'] ?? '')) === '1' ? '1' : '0';
        $hmac = (string)($arguments['approvalHmac'] ?? '');
        $payload = $this->buildApprovalPayload($this->pageUid, $posted);
        if ($hmac !== '' && $this->isTrustedApprovalFlag($payload, $hmac)) {
            return $posted === '1';
        }

        return true;
    }

    private function buildApprovalPayload(int $pageUid, string $flag): string
    {
        return $pageUid . '|' . ($flag === '1' ? '1' : '0');
    }

    private function isValidCaptcha(string $submitted): bool
    {
        $submitted = trim($submitted);
        if ($submitted === '') {
            return false;
        }

        return $this->withCaptchaSession(function (array &$session) use ($submitted): string {
            $expected = (string)($session[self::CAPTCHA_SESSION_KEY] ?? '');
            if ($expected === '' || !hash_equals($expected, $submitted)) {
                return '0';
            }
            unset($session[self::CAPTCHA_SESSION_KEY]);

            return '1';
        }) === '1';
    }

    /**
     * @param callable(array<string, mixed>): string $callback
     */
    private function withCaptchaSession(callable $callback): string
    {
        $cookieId = (string)($this->request->getCookieParams()[self::CAPTCHA_SESSION_NAME] ?? '');
        if ($cookieId === '') {
            return '';
        }

        $previousName = session_name();
        $previousId = session_id();
        $wasActive = session_status() === PHP_SESSION_ACTIVE;
        if ($wasActive) {
            session_write_close();
        }

        session_name(self::CAPTCHA_SESSION_NAME);
        session_id($cookieId);
        session_start();
        $result = $callback($_SESSION);
        session_write_close();

        session_name($previousName);
        if ($wasActive && $previousId !== '') {
            session_id($previousId);
            session_start();
        }

        return $result;
    }

    private function trimCommentField(string $value): string
    {
        return preg_replace('/^\s+|\s+$/u', '', $value) ?? '';
    }

    private function isBlankCommentText(string $value): bool
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/\s+/u', '', $value) ?? '';

        return $value === '';
    }

    private function hmacStoragePid(string $pid): string
    {
        if ($pid === '') {
            return '';
        }
        if (class_exists(HashService::class)) {
            return GeneralUtility::makeInstance(HashService::class)->hmac($pid, self::STORAGE_PID_HMAC_SECRET);
        }

        // @extensionScannerIgnoreLine
        return GeneralUtility::hmac($pid, self::STORAGE_PID_HMAC_SECRET);
    }

    private function hmacApprovalFlag(string $payload): string
    {
        if ($payload === '') {
            return '';
        }
        if (class_exists(HashService::class)) {
            return GeneralUtility::makeInstance(HashService::class)->hmac($payload, self::APPROVAL_HMAC_SECRET);
        }

        // @extensionScannerIgnoreLine
        return GeneralUtility::hmac($payload, self::APPROVAL_HMAC_SECRET);
    }

    private function hmacCaptchaMode(string $payload): string
    {
        if ($payload === '') {
            return '';
        }
        if (class_exists(HashService::class)) {
            return GeneralUtility::makeInstance(HashService::class)->hmac($payload, self::CAPTCHA_MODE_HMAC_SECRET);
        }

        // @extensionScannerIgnoreLine
        return GeneralUtility::hmac($payload, self::CAPTCHA_MODE_HMAC_SECRET);
    }

    private function isTrustedStoragePid(string $pid, string $hmac): bool
    {
        return $pid !== '' && $hmac !== '' && hash_equals($this->hmacStoragePid($pid), $hmac);
    }

    private function isTrustedApprovalFlag(string $payload, string $hmac): bool
    {
        return $payload !== '' && $hmac !== '' && hash_equals($this->hmacApprovalFlag($payload), $hmac);
    }

    private function isTrustedCaptchaMode(string $payload, string $hmac): bool
    {
        return $payload !== '' && $hmac !== '' && hash_equals($this->hmacCaptchaMode($payload), $hmac);
    }
}
