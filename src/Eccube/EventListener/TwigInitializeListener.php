<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Eccube\EventListener;

use Detection\MobileDetect;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\AuthorityRole;
use Eccube\Entity\BaseInfo;
use Eccube\Entity\Layout;
use Eccube\Entity\Master\DeviceType;
use Eccube\Entity\Member;
use Eccube\Repository\AuthorityRoleRepository;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Repository\BlockPositionRepository;
use Eccube\Repository\LayoutRepository;
use Eccube\Repository\Master\DeviceTypeRepository;
use Eccube\Repository\PageLayoutRepository;
use Eccube\Repository\PageRepository;
use Eccube\Request\Context;
use Eccube\Service\SiteStructuredDataService;
use Eccube\Service\SystemService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

class TwigInitializeListener implements EventSubscriberInterface
{
    /**
     * サイト共通の構造化データ（WebSite / Organization）を出力するルート名.
     *
     * トップページと「当サイトについて」の 2 ページに限定する.
     */
    private const SITE_STRUCTURED_DATA_ROUTES = ['homepage', 'help_about'];

    /**
     * @var bool 初期化済かどうか.
     */
    protected bool $initialized = false;

    /**
     * TwigInitializeListener constructor.
     */
    public function __construct(protected Environment $twig, protected BaseInfoRepository $baseInfoRepository, protected PageRepository $pageRepository, protected PageLayoutRepository $pageLayoutRepository, protected BlockPositionRepository $blockPositionRepository, protected DeviceTypeRepository $deviceTypeRepository, private readonly AuthorityRoleRepository $authorityRoleRepository, private EccubeConfig $eccubeConfig, protected Context $requestContext, private readonly MobileDetect $mobileDetector, private readonly UrlGeneratorInterface $router, private readonly LayoutRepository $layoutRepository, protected SystemService $systemService, private readonly SiteStructuredDataService $siteStructuredDataService)
    {
    }

    /**
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if ($this->initialized) {
            return;
        }

        $BaseInfo = $this->baseInfoRepository->get();
        $this->twig->addGlobal('BaseInfo', $BaseInfo);

        if ($this->requestContext->isAdmin()) {
            $this->setAdminGlobals($event);
        } else {
            $this->setFrontVariables($event, $BaseInfo);
        }

        $this->initialized = true;
    }

    /**
     * セッションストレージが読み込まれた後に、フロント表示用 Twig グローバルをセットする.
     * （onKernelRequest priority 6 より後に実行するため -20 で登録）
     */
    public function setIsAdminLoggedInOnFrontGlobal(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if ($this->requestContext->isAdmin()) {
            return;
        }

        $request = $event->getRequest();
        // セッション Cookie が無いリクエストでは触れない（Session::has() がセッション開始を引き起こすのを避ける）
        if (!$request->hasPreviousSession()) {
            $this->twig->addGlobal('isAdminLoggedInOnFront', false);

            return;
        }

        $session = $request->getSession();
        if (!$session->isStarted()) {
            $session->start();
        }

        $this->twig->addGlobal('isAdminLoggedInOnFront', $session->has('_security_admin'));
    }

    /**
     * @throws NonUniqueResultException
     */
    public function setFrontVariables(RequestEvent $event, ?BaseInfo $BaseInfo = null): void
    {
        // 呼び出し元（onKernelRequest）が取得済みの BaseInfo を渡す。
        // 引数は後方互換のため任意にしており、渡されなければここで取得する。
        $BaseInfo ??= $this->baseInfoRepository->get();
        $request = $event->getRequest();
        $attributes = $request->attributes;
        $route = $attributes->get('_route');
        if ($route == 'user_data') {
            $routeParams = $attributes->get('_route_params', []);
            $route = $routeParams['route'] ?? $attributes->get('route', '');
        }

        $type = DeviceType::DEVICE_TYPE_PC;
        if ($this->mobileDetector->isMobile()) {
            $type = DeviceType::DEVICE_TYPE_MB;
        }

        // URLからPageを取得
        $Page = $this->pageRepository->getPageByRoute($route);

        $PageLayouts = $Page->getPageLayouts();

        // Pageに紐づくLayoutからDeviceTypeが一致するLayoutを探す
        $Layout = null;
        foreach ($PageLayouts as $PageLayout) {
            if ($PageLayout->getDeviceTypeId() == $type) {
                $Layout = $PageLayout->getLayout();
                break;
            }
        }

        // Pageに紐づくLayoutにDeviceTypeが一致するLayoutがない場合はPCのレイアウトを探す
        if (!$Layout) {
            log_info('fallback to PC layout');
            foreach ($PageLayouts as $PageLayout) {
                if ($PageLayout->getDeviceTypeId() == DeviceType::DEVICE_TYPE_PC) {
                    $Layout = $PageLayout->getLayout();
                    break;
                }
            }
        }

        // 管理者ログインしている場合にページレイアウトのプレビューが可能
        if ($request->get('preview')) {
            $is_admin = $request->getSession()->has('_security_admin');
            if ($is_admin) {
                $Layout = $this->layoutRepository->get(Layout::DEFAULT_LAYOUT_PREVIEW_PAGE);

                $this->twig->addGlobal('Layout', $Layout);
                $this->twig->addGlobal('Page', $Page);
                $this->twig->addGlobal('title', $Page->getName());

                return;
            }
        }

        if ($Layout) {
            // lazy loadを制御するため, Layoutを取得しなおす.
            $Layout = $this->layoutRepository->get($Layout->getId());
        } else {
            // Layoutのデータがない場合は空のLayoutをセット
            $Layout = new Layout();
        }

        $this->twig->addGlobal('Layout', $Layout);
        $this->twig->addGlobal('Page', $Page);
        $this->twig->addGlobal('title', $Page->getName());
        $this->twig->addGlobal('isMaintenance', $this->systemService->isMaintenanceMode());
        $this->twig->addGlobal('isDebugMode', env('APP_DEBUG'));
        // サイト共通の構造化データ（WebSite / Organization）はトップページと「当サイトについて」にだけ出力する。
        // Google の Organization ドキュメントが「トップページか組織を説明する単一ページを推奨。
        // サイトの全ページに含める必要はない」としているため、対象外では組み立て自体を行わない。
        $this->twig->addGlobal(
            'site_json_ld',
            in_array($route, self::SITE_STRUCTURED_DATA_ROUTES, true)
                ? $this->siteStructuredDataService->createWebSiteJsonLd($BaseInfo)
                : []
        );
    }

    public function setAdminGlobals(RequestEvent $event): void
    {
        // メニュー表示用配列.
        $menus = [];
        $this->twig->addGlobal('menus', $menus);

        // メニューの権限制御.
        $eccubeNav = $this->eccubeConfig['eccube_nav'];

        $Member = $this->requestContext->getCurrentUser();
        if ($Member instanceof Member) {
            $AuthorityRoles = $this->authorityRoleRepository->findBy(['Authority' => $Member->getAuthority()]);
            $baseUrl = $event->getRequest()->getBaseUrl().'/'.$this->eccubeConfig['eccube_admin_route'];
            $eccubeNav = $this->getDisplayEccubeNav($eccubeNav, $AuthorityRoles, $baseUrl);
        }
        $this->twig->addGlobal('eccubeNav', $eccubeNav);
        $this->twig->addGlobal('isMaintenance', $this->systemService->isMaintenanceMode());
        $this->twig->addGlobal('isDebugMode', env('APP_DEBUG'));

        // 読み取り専用の判定は RestrictFileUploadListener が行い, ここでは結果を渡すだけにする.
        // 対象ルートの一覧を二重に持たないため
        $attributes = $event->getRequest()->attributes;
        $this->twig->addGlobal('isReadOnlyScreen', $attributes->getBoolean(RestrictFileUploadListener::READ_ONLY_ATTRIBUTE));
        $this->twig->addGlobal('isRestrictableScreen', $attributes->getBoolean(RestrictFileUploadListener::RESTRICTABLE_ATTRIBUTE));
        $this->twig->addGlobal('readOnlyCommand', $attributes->get(RestrictFileUploadListener::READ_ONLY_COMMAND_ATTRIBUTE));
    }

    /**
     * URLに対する権限有無チェックして表示するNavを返す
     *
     * @param array<string, array<string, mixed>> $parentNav
     * @param AuthorityRole[] $AuthorityRoles
     *
     * @return array<string, array<string, mixed>>
     */
    private function getDisplayEccubeNav(array $parentNav, array $AuthorityRoles, string $baseUrl): array
    {
        foreach ($parentNav as $key => $childNav) {
            if (array_key_exists('children', $childNav) && count($childNav['children']) > 0) {
                // 子のメニューがある場合は子の権限チェック
                $parentNav[$key]['children'] = $this->getDisplayEccubeNav($childNav['children'], $AuthorityRoles, $baseUrl);

                if (count($parentNav[$key]['children']) <= 0) {
                    // 子が存在しない場合は配列から削除
                    unset($parentNav[$key]);
                }
            } elseif (array_key_exists('url', $childNav)) {
                // 子のメニューがなく、URLが設定されている場合は権限があるURLか確認
                $param = array_key_exists('param', $childNav) ? $childNav['param'] : [];
                $url = $this->router->generate($childNav['url'], $param);
                foreach ($AuthorityRoles as $AuthorityRole) {
                    $denyUrl = str_replace('/', '\/', $baseUrl.$AuthorityRole->getDenyUrl());
                    // AuthorityVoter と同じく、照合できない拒否URL(正規表現として不正など)は拒否として扱う。
                    // 警告を例外に変える debug 時でも 500 にしないよう、@ で抑えて戻り値 false を拾う。
                    $matched = @preg_match("/^({$denyUrl})/i", $url);
                    if (1 === $matched || false === $matched) {
                        // 権限がないURLの場合は配列から削除
                        unset($parentNav[$key]);
                        break;
                    }
                }
            }
        }

        return $parentNav;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [
                // SecurityServiceProviderで、認証処理が完了した後に実行.
                ['onKernelRequest', 6],
                // Security / Session より後（高い priority が先に実行される）
                ['setIsAdminLoggedInOnFrontGlobal', -20],
            ],
        ];
    }
}
