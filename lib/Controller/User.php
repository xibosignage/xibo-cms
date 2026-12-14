<?php
/*
 * Xibo Digital Signage
 * Copyright (C) 2006-2026 Xibo Signage Ltd
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * This program is also available under a commercial licence from
 * Xibo Signage Ltd. See https://xibosignage.com/terms
 */
namespace Xibo\Controller;

use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;
use RobThree\Auth\Algorithm;
use RobThree\Auth\TwoFactorAuth;
use Slim\Http\Response as Response;
use Slim\Http\ServerRequest as Request;
use Xibo\Entity\Permission;
use Xibo\Event\FolderTouchEvent;
use Xibo\Event\LayoutOwnerChangeEvent;
use Xibo\Event\LayoutSharingChangeEvent;
use Xibo\Event\ParsePermissionEntityEvent;
use Xibo\Event\UserDeleteEvent;
use Xibo\Factory\ApplicationFactory;
use Xibo\Factory\PermissionFactory;
use Xibo\Factory\SessionFactory;
use Xibo\Factory\UserFactory;
use Xibo\Factory\UserGroupFactory;
use Xibo\Factory\UserTypeFactory;
use Xibo\Helper\ByteFormatter;
use Xibo\Helper\DateFormatHelper;
use Xibo\Helper\QuickChartQRProvider;
use Xibo\Helper\Random;
use Xibo\Helper\Translate;
use Xibo\Middleware\Actions;
use Xibo\Service\BrandServiceInterface;
use Xibo\Service\MediaService;
use Xibo\Support\Exception\AccessDeniedException;
use Xibo\Support\Exception\ConfigurationException;
use Xibo\Support\Exception\GeneralException;
use Xibo\Support\Exception\InvalidArgumentException;
use Xibo\Support\Exception\NotFoundException;

/**
 * Class User
 * @package Xibo\Controller
 */
class User extends Base
{
    /**
     * The subset of global CMS settings /user/me exposes to every authenticated user
     * (regardless of privilege level). Anything not listed here stays out of the
     * response.
     */
    private const EXPOSED_SETTINGS_KEYS = [
        'defaultTimezone',
        'LIBRARY_SIZE_LIMIT_KB',
        'DEFAULT_LAT',
        'DEFAULT_LONG',
        'FOLDERS_ALLOW_SAVE_IN_ROOT',
        'SETTING_LIBRARY_TIDY_ENABLED',
        'SYSTEM_USER',
        'DISPLAY_LOCK_NAME_TO_DEVICENAME',
        'DATASET_HARD_ROW_LIMIT',
        'DEFAULT_DYNAMIC_PLAYLIST_MAXNUMBER_LIMIT',
        'DEFAULT_DYNAMIC_PLAYLIST_MAXNUMBER',
        'PLAYLIST_STATS_ENABLED_DEFAULT',
        'SCHEDULE_WITH_VIEW_PERMISSION',
        'LAYOUT_COPY_MEDIA_CHECKB',
        'LIBRARY_MEDIA_UPDATEINALL_CHECKB',
        'LIBRARY_MEDIA_DELETEOLDVER_CHECKB',
        'DISPLAY_PROFILE_CURRENT_LAYOUT_STATUS_ENABLED',
        'DISPLAY_PROFILE_SCREENSHOT_INTERVAL_ENABLED',
    ];

    public function __construct(
        private readonly UserFactory $userFactory,
        private readonly UserTypeFactory $userTypeFactory,
        private readonly UserGroupFactory $userGroupFactory,
        private readonly PermissionFactory $permissionFactory,
        private readonly ApplicationFactory $applicationFactory,
        private readonly SessionFactory $sessionFactory,
        private readonly MediaService $mediaService,
        private readonly BrandServiceInterface $brandService
    ) {
    }

    private function getMediaService(\Xibo\Entity\User $user): MediaService
    {
        $this->mediaService->setUser($user);
        return $this->mediaService;
    }

    /**
     * A changed password ends the user's other sessions and the access of every application they approved.
     * The session making the change stays logged in when it belongs to the user, the same as a logout from the
     * Sessions page.
     * @param int $userId
     */
    private function endAccessAfterPasswordChange(int $userId): void
    {
        if ($userId === (int)$this->getUser()->userId) {
            $this->sessionFactory->expireByUserIdExceptSessionId($userId, session_id());
        } else {
            $this->sessionFactory->expireByUserId($userId);
        }

        foreach ($this->applicationFactory->getAuthorisedByUserId($userId) as $application) {
            $this->applicationFactory->revokeAccess(
                $application['id'],
                $application['name'],
                $userId,
                'Password changed'
            );
        }
    }

    /**
     * Home Page
     * this redirects to the appropriate page for this user.
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws \Xibo\Support\Exception\GeneralException
     */
    public function home(Request $request, Response $response): Response|ResponseInterface
    {
        // Should we show this user the welcome page?
        // Redirects go through rootUri() so sub-folder/alias installs (e.g. /cms/) resolve.
        if ($this->getUser()->newUserWizard == 0) {
            return $response->withRedirect($this->getConfig()->rootUri() . 'welcome');
        }

        // User wizard seen, go to the React dashboard
        $this->getLog()->debug('Showing the homepage: ' . $this->getUser()->homePageId);

        return $response->withRedirect($this->getConfig()->rootUri() . 'dashboard');
    }

    #[OA\Get(
        path: '/user/me',
        operationId: 'userMe',
        description: 'Get my details',
        summary: 'Get Me',
        tags: ['user']
    )]
    #[OA\Response(
        response: 200,
        description: 'successful operation',
        content: new OA\JsonContent(ref: '#/components/schemas/User')
    )]
    /**
     * Me
     *
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws \Xibo\Support\Exception\GeneralException
     */
    public function myDetails(Request $request, Response $response): Response|ResponseInterface
    {
        $allSettings = $this->getConfig()->getSettings();
        $settings = array_intersect_key($allSettings, array_flip(self::EXPOSED_SETTINGS_KEYS));

        // Date format
        $settings['DATE_FORMAT_JS'] = DateFormatHelper::convertPhpToMomentFormat($allSettings['DATE_FORMAT']);
        $settings['TIME_FORMAT_JS'] = DateFormatHelper::convertPhpToMomentFormat(
            DateFormatHelper::extractTimeFormat($allSettings['DATE_FORMAT'])
        );

        $settings['translate'] = [
            'locale' => Translate::GetLocale(),
            'jsLocale' => Translate::getRequestedJsLocale(),
            'jsShortLocale' => Translate::getRequestedJsLocale(['short' => true])
        ];
        $settings['accountId'] = defined('ACCOUNT_ID') ? constant('ACCOUNT_ID') : null;

        // Per-user preferences (stored on the user's own options, not the global setting
        // table) - defaults mirror what the Preferences form has always assumed client-side.
        $settings['useLibraryDuration'] = $this->getUser()->getOptionValue('useLibraryDuration', 0);
        $settings['showThumbnailColumn'] = $this->getUser()->getOptionValue('showThumbnailColumn', 1);
        $settings['rememberFolderTreeStateGlobally'] = $this->getUser()->getOptionValue(
            'rememberFolderTreeStateGlobally',
            1
        );

        $brandConfig = $this->brandService->getConfig();

        $branding = [
            'productName' => $brandConfig['productName'] ?? 'Xibo Digital Signage',
            'appName'     => $brandConfig['appName']     ?? 'Xibo',
            'logoUrl'     => $this->brandService->getAssetUrl(BrandServiceInterface::SLOT_LOGO),
            'logoDarkUrl' => $this->brandService->getAssetUrl(BrandServiceInterface::SLOT_LOGO_DARK),
            'faviconUrl'  => $this->brandService->getAssetUrl(BrandServiceInterface::SLOT_LOGO_ICON),
            'cssUrl'      => $this->brandService->getStylesheetUrl(),
            'supportUrl'  => $brandConfig['supportUrl']  ?? 'https://xibosignage.com',
        ];

        // Cloud metadata.
        // Only surfaced to super admins on Xibo-themed Cloud instances.
        $cloudHosting = null;
        if ($this->getUser()->isSuperAdmin()
            && $branding['appName'] === 'Xibo'
            && !empty($this->getConfig()->getSetting('cloud_renewal_date'))
        ) {
            $cloudHosting = [
                'renewalDate' => $this->getConfig()->getSetting('cloud_renewal_date'),
                'isDemo'      => $this->getConfig()->getSetting('cloud_demo') == 1,
                'isMonthly'   => $this->getConfig()->getSetting('cloud_monthly') == 1,
                'willRenew'   => $this->getConfig()->getSetting('cloud_renewal_status') == 1,
            ];
        }

        // SAML: is the logout button usable? Hide it when SAML is configured but the
        // IdP doesn't support Single Logout - a local-only logout would just get the
        // user silently signed back in via SSO on their next protected-page visit.
        $samlEnabled = !empty($this->getConfig()->samlSettings);
        $hideLogoutButton = $samlEnabled && !$this->getConfig()->isSamlSloSupported();

        // A request made on behalf of this user (someone else making it as them) isn't sent to their forced
        // password change. Only this response says so: never the user, which other requests in that state save.
        $details = $this->getUser()->toArray();
        if ($request->getAttribute(Actions::ON_BEHALF_OF_USER) === true) {
            $details['isPasswordChangeRequired'] = 0;
        }

        return $response->withJson(array_merge($details, [
            'settings' => $settings,
            'features' => $this->getUserFeatures(),
            'branding' => $branding,
            'cloudHosting' => $cloudHosting,
            'samlEnabled' => $samlEnabled,
            'hideLogoutButton' => $hideLogoutButton,
        ]));
    }

    #[OA\Get(
        path: '/user',
        operationId: 'userSearch',
        description: 'Search users',
        summary: 'User Search',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'userId',
        description: 'Filter by User Id',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'userName',
        description: 'Filter by User Name',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'userTypeId',
        description: 'Filter by UserType Id',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'retired',
        description: 'Filter by Retired',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'sortBy',
        description: 'Specifies which field the results are sorted by. Used together with sortDir',
        in: 'query',
        required: false,
        schema: new OA\Schema(
            type: 'string',
            enum: [
                'userId',
                'userName',
                'firstName',
                'lastName',
                'email',
                'homeFolder',
                'libraryQuotaFormatted',
                'lastAccessed',
                'retired',
                'twoFactorDescription',
                'phone',
                'ref1',
                'ref2',
                'ref3',
                'ref4',
                'ref5'
            ]
        )
    )]
    #[OA\Parameter(
        name: 'sortDir',
        description: 'Sort direction',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'])
    )]
    #[OA\Response(
        response: 200,
        description: 'successful operation',
        headers: [
            new OA\Header(
                header: 'X-Total-Count',
                description: 'The total number of records',
                schema: new OA\Schema(type: 'integer')
            )
        ],
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: '#/components/schemas/User')
        )
    )]
    /**
     * Prints the user information in a table based on a check box selection
     *
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function grid(Request $request, Response $response): Response|ResponseInterface
    {
        $sanitizedParams = $this->getSanitizer($request->getQueryParams());

        // Load results into an array
        $users = $this->userFactory->query(
            $this->gridRenderSort($sanitizedParams, $this->isJson($request)),
            $this->getUserFilters($sanitizedParams)
        );

        foreach ($users as $user) {
            $this->decorateUserProperties($user);
        }

        if ($this->isJson($request) || $this->isApi($request)) {
            return $response
                ->withStatus(200)
                ->withHeader('X-Total-Count', $this->userFactory->countLast())
                ->withJson($users);
        } else {
            // TODO remove layout editor is updated.
            $this->getState()->template = 'grid';
            $this->getState()->recordsTotal = $this->userFactory->countLast();
            $this->getState()->setData($users);

            return $this->render($request, $response);
        }
    }

    #[OA\Get(
        path: '/user/{userId}',
        operationId: 'userSearchById',
        description: 'Get the User object specified by the provided userId',
        summary: 'User Search by ID',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'userId',
        description: 'Numeric ID of the User to get',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Response(
        response: 200,
        description: 'successful operation',
        content: new OA\JsonContent(ref: '#/components/schemas/User')
    )]
    /**
     * @param Request $request
     * @param Response $response
     * @param $id
     * @return Response|ResponseInterface
     * @throws InvalidArgumentException
     * @throws NotFoundException
     */
    public function searchById(Request $request, Response $response, $id): Response|ResponseInterface
    {
        // A reserved user is only found by itself.
        if ((int)$id !== (int)$this->getUser()->userId) {
            $this->userFactory->assertNotReserved((int)$id);
        }

        $user = $this->userFactory->getById($id, false);
        $user->setChildAclDependencies($this->userGroupFactory);
        $user->load();
        $this->decorateUserProperties($user);

        return $response
            ->withStatus(200)
            ->withJson($user);
    }

    #[OA\Post(
        path: '/user',
        operationId: 'userAdd',
        description: 'Add a new User',
        summary: 'Add User',
        tags: ['user']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/x-www-form-urlencoded',
            schema: new OA\Schema(
                required: [
                    'userName',
                    'userTypeId',
                    'homePageId',
                    'password',
                    'groupId',
                    'newUserWizard',
                    'hideNavigation'
                ],
                properties: [
                    new OA\Property(property: 'userName', description: 'The User Name', type: 'string'),
                    new OA\Property(property: 'email', description: 'The user email address', type: 'string'),
                    new OA\Property(property: 'userTypeId', description: 'The user type ID', type: 'integer'),
                    new OA\Property(
                        property: 'homePageId',
                        description: 'The homepage to use for this User',
                        type: 'string',
                        enum: [
                            'statusdashboard.view',
                            'icondashboard.view',
                            'mediamanager.view',
                            'playlistdashboard.view'
                        ]
                    ),
                    new OA\Property(
                        property: 'libraryQuota',
                        description: 'The users library quota in kilobytes',
                        type: 'integer'
                    ),
                    new OA\Property(property: 'password', description: 'The users password', type: 'string'),
                    new OA\Property(
                        property: 'groupId',
                        description: 'The inital user group for this User',
                        type: 'integer'
                    ),
                    new OA\Property(property: 'firstName', description: 'The users first name', type: 'string'),
                    new OA\Property(property: 'lastName', description: 'The users last name', type: 'string'),
                    new OA\Property(property: 'phone', description: 'The users phone number', type: 'string'),
                    new OA\Property(property: 'ref1', description: 'Reference 1', type: 'string'),
                    new OA\Property(property: 'ref2', description: 'Reference 2', type: 'string'),
                    new OA\Property(property: 'ref3', description: 'Reference 3', type: 'string'),
                    new OA\Property(property: 'ref4', description: 'Reference 4', type: 'string'),
                    new OA\Property(property: 'ref5', description: 'Reference 5', type: 'string'),
                    new OA\Property(
                        property: 'newUserWizard',
                        description: 'Flag indicating whether to show the new user guide',
                        type: 'integer'
                    ),
                    new OA\Property(
                        property: 'hideNavigation',
                        description: 'Flag indicating whether to hide the navigation',
                        type: 'integer'
                    ),
                    new OA\Property(
                        property: 'isPasswordChangeRequired',
                        description: 'A flag indicating whether password change should be forced for this user',
                        type: 'integer'
                    )
                ]
            )
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'successful operation',
        headers: [
            new OA\Header(
                header: 'Location',
                description: 'Location of the new record',
                schema: new OA\Schema(type: 'string')
            )
        ],
        content: new OA\JsonContent(ref: '#/components/schemas/User')
    )]
    /**
     * Adds a user
     *
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function add(Request $request, Response $response): Response|ResponseInterface
    {
        // Only group admins or super admins can create Users.
        if (!$this->getUser()->isSuperAdmin() && !$this->getUser()->isGroupAdmin()) {
            throw new AccessDeniedException(__('Only super and group admins can create users'));
        }

        $sanitizedParams = $this->getSanitizer($request->getParams());
        // Build a user entity and save it
        $user = $this->userFactory->create();
        $user->setChildAclDependencies($this->userGroupFactory);

        $user->userName = $sanitizedParams->getString('userName');
        $this->checkUserNameAllowed($user);
        $user->email = $this->getTrimmedEmail($sanitizedParams);
        $this->checkEmailNotTaken($user, __('Another user already has this email.'));
        $user->homePageId = $sanitizedParams->getString('homePageId');
        $user->libraryQuota = $sanitizedParams->getInt('libraryQuota', ['default' => 0]);
        $user->setNewPassword($sanitizedParams->getString('password'));

        // Are user home folders enabled? If not, use the default.
        if ($this->getUser()->featureEnabled('folder.userHome')) {
            $user->homeFolderId = $sanitizedParams->getInt('homeFolderId', ['default' => 1]);
        } else {
            $user->homeFolderId = 1;
        }

        if ($this->getUser()->isSuperAdmin()) {
            $user->userTypeId = $sanitizedParams->getInt('userTypeId');
            $user->isSystemNotification = $sanitizedParams->getCheckbox('isSystemNotification');
            $user->isDisplayNotification = $sanitizedParams->getCheckbox('isDisplayNotification');
        } else {
            $user->userTypeId = 3;
            $user->isSystemNotification = 0;
            $user->isDisplayNotification = 0;
        }

        $user->firstName = $sanitizedParams->getString('firstName');
        $user->lastName = $sanitizedParams->getString('lastName');
        $user->phone = $sanitizedParams->getString('phone');
        $user->ref1 = $sanitizedParams->getString('ref1');
        $user->ref2 = $sanitizedParams->getString('ref2');
        $user->ref3 = $sanitizedParams->getString('ref3');
        $user->ref4 = $sanitizedParams->getString('ref4');
        $user->ref5 = $sanitizedParams->getString('ref5');

        // Options
        $user->newUserWizard = $sanitizedParams->getCheckbox('newUserWizard');
        $user->setOptionValue('hideNavigation', $sanitizedParams->getCheckbox('hideNavigation'));
        $user->isPasswordChangeRequired = $sanitizedParams->getCheckbox('isPasswordChangeRequired');

        // Initial user group
        $group = $this->userGroupFactory->getById($sanitizedParams->getInt('groupId'));

        if ($group->isUserSpecific == 1) {
            throw new InvalidArgumentException(__('Invalid user group selected'), 'groupId');
        }

        // Save the user
        $user->save();

        // Assign the initial group
        $group->assignUser($user);
        $group->save(['validate' => false]);

        // Handle enabled features for the homepage.
        if (!empty($user->homePageId)) {
            $homepage = $this->userGroupFactory->getHomepageByName($user->homePageId);
            if (!empty($homepage->feature) && !$user->featureEnabled($homepage->feature)) {
                throw new InvalidArgumentException(
                    __('User does not have the enabled Feature for this Dashboard'),
                    'homePageId'
                );
            }
        }

        // Return
        return $response
            ->withStatus(201)
            ->withJson($user);
    }

    #[OA\Put(
        path: '/user/{userId}',
        operationId: 'userEdit',
        description: 'Edit existing User',
        summary: 'Edit User',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'userId',
        description: 'The user ID to edit',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/x-www-form-urlencoded',
            schema: new OA\Schema(
                required: ['userName', 'userTypeId', 'homePageId', 'newUserWizard', 'hideNavigation'],
                properties: [
                    new OA\Property(property: 'userName', description: 'The User Name', type: 'string'),
                    new OA\Property(property: 'email', description: 'The user email address', type: 'string'),
                    new OA\Property(property: 'userTypeId', description: 'The user type ID', type: 'integer'),
                    new OA\Property(
                        property: 'homePageId',
                        description: 'The homepage to use for this User',
                        type: 'string',
                        enum: [
                            'statusdashboard.view',
                            'icondashboard.view',
                            'mediamanager.view',
                            'playlistdashboard.view'
                        ]
                    ),
                    new OA\Property(
                        property: 'libraryQuota',
                        description: 'The users library quota in kilobytes',
                        type: 'integer'
                    ),
                    new OA\Property(property: 'newPassword', description: 'New User password', type: 'string'),
                    new OA\Property(property: 'retypeNewPassword', description: 'Repeat the new User password', type: 'string'), // phpcs:ignore
                    new OA\Property(
                        property: 'retired',
                        description: 'Flag indicating whether to retire this user',
                        type: 'integer'
                    ),
                    new OA\Property(property: 'firstName', description: 'The users first name', type: 'string'),
                    new OA\Property(property: 'lastName', description: 'The users last name', type: 'string'),
                    new OA\Property(property: 'phone', description: 'The users phone number', type: 'string'),
                    new OA\Property(property: 'ref1', description: 'Reference 1', type: 'string'),
                    new OA\Property(property: 'ref2', description: 'Reference 2', type: 'string'),
                    new OA\Property(property: 'ref3', description: 'Reference 3', type: 'string'),
                    new OA\Property(property: 'ref4', description: 'Reference 4', type: 'string'),
                    new OA\Property(property: 'ref5', description: 'Reference 5', type: 'string'),
                    new OA\Property(
                        property: 'newUserWizard',
                        description: 'Flag indicating whether to show the new user guide',
                        type: 'integer'
                    ),
                    new OA\Property(
                        property: 'hideNavigation',
                        description: 'Flag indicating whether to hide the navigation',
                        type: 'integer'
                    ),
                    new OA\Property(
                        property: 'isPasswordChangeRequired',
                        description: 'A flag indicating whether password change should be forced for this user', // phpcs:ignore
                        type: 'integer'
                    )
                ]
            )
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'successful operation',
        headers: [
            new OA\Header(
                header: 'Location',
                description: 'Location of the new record',
                schema: new OA\Schema(type: 'string')
            )
        ],
        content: new OA\JsonContent(ref: '#/components/schemas/User')
    )]
    /**
     * Edit a user
     *
     * @param Request $request
     * @param Response $response
     * @param int $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function edit(Request $request, Response $response, int $id): Response|ResponseInterface
    {
        $user = $this->userFactory->getById($id);

        // A reserved user can't be managed here.
        $this->userFactory->assertNotReserved((int)$user->userId);

        if (!$this->getUser()->checkEditable($user)) {
            throw new AccessDeniedException();
        }

        $this->getLog()->debug('User Edit process started.');

        $sanitizedParams = $this->getSanitizer($request->getParams());
        // Build a user entity and save it
        $user->setChildAclDependencies($this->userGroupFactory);
        $user->load();
        $user->userName = $sanitizedParams->getString('userName');
        $this->checkUserNameAllowed($user);
        $user->email = $this->getTrimmedEmail($sanitizedParams);
        $this->checkEmailNotTaken($user, __('Another user already has this email.'));
        $user->homePageId = $sanitizedParams->getString('homePageId');
        $user->libraryQuota = $sanitizedParams->getInt('libraryQuota', ['default' => $user->libraryQuota]);
        $user->retired = $sanitizedParams->getCheckbox('retired');

        // Are user home folders enabled? Don't change unless they are.
        if ($this->getUser()->featureEnabled('folder.userHome')) {
            $user->homeFolderId = $sanitizedParams->getInt('homeFolderId', ['default' => 1]);
        }

        // Some configuration is only avaialble to super admins.
        if ($this->getUser()->isSuperAdmin()) {
            $user->userTypeId = $sanitizedParams->getInt('userTypeId');
            if ($user->retired === 1) {
                $user->isSystemNotification = 0;
                $user->isDisplayNotification = 0;
                $user->isDataSetNotification = 0;
                $user->isCustomNotification = 0;
                $user->isLayoutNotification = 0;
                $user->isLibraryNotification = 0;
                $user->isReportNotification = 0;
                $user->isScheduleNotification = 0;
            } else {
                $user->isSystemNotification = $sanitizedParams->getCheckbox('isSystemNotification');
                $user->isDisplayNotification = $sanitizedParams->getCheckbox('isDisplayNotification');
                $user->isDataSetNotification = $sanitizedParams->getCheckbox('isDataSetNotification');
                $user->isCustomNotification = $sanitizedParams->getCheckbox('isCustomNotification');
                $user->isLayoutNotification = $sanitizedParams->getCheckbox('isLayoutNotification');
                $user->isLibraryNotification = $sanitizedParams->getCheckbox('isLibraryNotification');
                $user->isReportNotification = $sanitizedParams->getCheckbox('isReportNotification');
                $user->isScheduleNotification = $sanitizedParams->getCheckbox('isScheduleNotification');
            }
        }

        $user->firstName = $sanitizedParams->getString('firstName');
        $user->lastName = $sanitizedParams->getString('lastName');
        $user->phone = $sanitizedParams->getString('phone');
        $user->ref1 = $sanitizedParams->getString('ref1');
        $user->ref2 = $sanitizedParams->getString('ref2');
        $user->ref3 = $sanitizedParams->getString('ref3');
        $user->ref4 = $sanitizedParams->getString('ref4');
        $user->ref5 = $sanitizedParams->getString('ref5');

        // Options
        $user->newUserWizard = $sanitizedParams->getCheckbox('newUserWizard');
        $user->setOptionValue('hideNavigation', $sanitizedParams->getCheckbox('hideNavigation'));
        $user->isPasswordChangeRequired = $sanitizedParams->getCheckbox('isPasswordChangeRequired');

        $this->getLog()->debug('Params read');

        // Handle enabled features for the homepage.
        $homepage = $this->userGroupFactory->getHomepageByName($user->homePageId);
        if (!empty($homepage->feature) && !$user->featureEnabled($homepage->feature)) {
            throw new InvalidArgumentException(
                __('User does not have the enabled Feature for this Dashboard'),
                'homePageId'
            );
        }

        $this->getLog()->debug('Homepage validated.');

        $passwordChanged = false;

        // If we are a super admin
        if ($this->getUser()->userTypeId == 1) {
            $newPassword = $sanitizedParams->getString('newPassword');
            $retypeNewPassword = $sanitizedParams->getString('retypeNewPassword');
            $disableTwoFactor = $sanitizedParams->getCheckbox('disableTwoFactor');

            if ($newPassword != null && $newPassword != '') {
                $this->getLog()->debug('New password provided, checking.');

                // Make sure they are the same
                if ($newPassword != $retypeNewPassword) {
                    throw new InvalidArgumentException(__('Passwords do not match'));
                }

                // Set the new password
                $user->setNewPassword($newPassword);
                $passwordChanged = true;
            }

            // super admin can clear the twoFactorTypeId and secret for the user.
            if ($disableTwoFactor) {
                $user->clearTwoFactor();
            }
        }

        $this->getLog()->debug('About to save.');

        // Save the user
        $user->save();

        if ($passwordChanged) {
            $this->endAccessAfterPasswordChange((int)$user->userId);
        }

        $this->getLog()->debug('User saved, about to return.');

        // Re-fetch the user before returning to ensure all fields are populated,
        // especially those omitted in the edit request.
        $user = $this->userFactory->getById($id);

        // Return
        return $response
            ->withStatus(200)
            ->withJson($user);
    }

    #[OA\Delete(
        path: '/user/{userId}',
        operationId: 'userDelete',
        description: 'Delete user',
        summary: 'User Delete',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'userId',
        description: 'Id of the user to delete',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'deleteAllItems',
        description: 'Flag indicating whether to delete all items owned by that user',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'reassignUserId',
        description: 'Reassign all items owned by this user to the specified user ID',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Response(
        response: 204,
        description: 'successful operation',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: '#/components/schemas/User')
        )
    )]
    /**
     * Deletes a User
     *
     * @param Request $request
     * @param Response $response
     * @param int $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws ConfigurationException
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function delete(Request $request, Response $response, int $id): Response|ResponseInterface
    {
        $user = $this->userFactory->getById($id);

        // A reserved user can't be managed here.
        $this->userFactory->assertNotReserved((int)$user->userId);
        $sanitizedParams = $this->getSanitizer($request->getParams());
        // System User
        if ($user->userId == $this->getConfig()->getSetting('SYSTEM_USER')) {
            throw new InvalidArgumentException(
                __('This User is set as System User and cannot be deleted.'),
                'userId'
            );
        }

        if (!$this->getUser()->checkDeleteable($user)) {
            throw new AccessDeniedException();
        }

        if ($this->getUser()->userId === $user->userId) {
            throw new InvalidArgumentException(__('Cannot delete your own User from the CMS.'));
        }

        if ($this->getUser()->isGroupAdmin() && $user->userTypeId !== 3) {
            throw new InvalidArgumentException(
                __('Group Admin cannot remove Super Admins or other Group Admins.')
            );
        }

        if ($sanitizedParams->getCheckbox('deleteAllItems') && $user->isSuperAdmin()) {
            throw new InvalidArgumentException(
                __(
                    'Cannot delete all items owned by a Super Admin, please reassign to a different User.'
                )
            );
        }

        $user->setChildAclDependencies($this->userGroupFactory);

        if ($sanitizedParams->getCheckbox('deleteAllItems') != 1) {
            // Do we have a userId to reassign content to?
            if ($sanitizedParams->getInt('reassignUserId') != null) {
                // Never to a reserved user.
                $this->userFactory->assertNotReserved($sanitizedParams->getInt('reassignUserId'));

                // Reassign all content owned by this user to the provided user
                $this->getLog()->debug(
                    sprintf(
                        'Reassigning content to new userId: %d',
                        $sanitizedParams->getInt('reassignUserId')
                    )
                );
                $this->getDispatcher()->dispatch(
                    new UserDeleteEvent(
                        $user,
                        'reassignAll',
                        $this->userFactory->getSystemUser(),
                        $this->userFactory->getById($sanitizedParams->getInt('reassignUserId'))
                    ),
                    UserDeleteEvent::$NAME,
                );
            } else {
                // Check to see if we have any child data that would prevent us from deleting
                /** @var UserDeleteEvent $countChildren */
                $countChildren = $this->getDispatcher()->dispatch(
                    new UserDeleteEvent(
                        $user,
                        'countChildren',
                        $this->userFactory->getSystemUser()
                    ),
                    UserDeleteEvent::$NAME
                );

                if ($countChildren->getReturnValue() > 0) {
                    throw new InvalidArgumentException(
                        sprintf(
                            __('This user cannot be deleted as it has %d child items'),
                            $countChildren->getReturnValue()
                        )
                    );
                }
            }
        }

        $this->getDispatcher()->dispatch(
            new UserDeleteEvent(
                $user,
                'delete',
                $this->userFactory->getSystemUser()
            ),
            UserDeleteEvent::$NAME
        );

        // Delete the user
        $user->delete();

        // Return
        $this->getState()->hydrate([
            'message' => sprintf(__('Deleted %s'), $user->userName),
            'id' => $user->userId
        ]);

        return $this->render($request, $response);
    }

    /**
     * @param \Slim\Http\ServerRequest $request
     * @param \Slim\Http\Response $response
     * @return ResponseInterface|\Slim\Http\Response
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\GeneralException
     */
    public function homepages(Request $request, Response $response): Response|ResponseInterface
    {
        // TODO change return when no longer used by old FE.

        // Only group admins or super admins can create Users.
        if (!$this->getUser()->isSuperAdmin() && !$this->getUser()->isGroupAdmin()) {
            throw new AccessDeniedException(__('Only super and group admins can create users'));
        }

        // Get all homepages accessible for a user group
        $params = $this->getSanitizer($request->getParams());
        $userId = $params->getInt('userId');

        if ($userId !== null) {
            $homepages = [];
            $user = $this->userFactory->getById($userId)
                ->setChildAclDependencies($this->userGroupFactory);

            foreach ($this->userGroupFactory->getHomepages() as $homepage) {
                if (empty($homepage->feature) || $user->featureEnabled($homepage->feature)) {
                    $homepages[] = $homepage;
                }
            }
        } else {
            $userTypeId = $params->getInt('userTypeId', [
                'throw' => function () {
                    throw new NotFoundException();
                }
            ]);

            if ($userTypeId == 1) {
                $homepages = $this->userGroupFactory->getHomepages();
            } else {
                $groupId = $params->getInt('groupId', [
                    'throw' => function () {
                        throw new NotFoundException();
                    }
                ]);
                $group = $this->userGroupFactory->getById($groupId);

                $homepages = [];
                foreach ($this->userGroupFactory->getHomepages() as $homepage) {
                    if (empty($homepage->feature) || in_array($homepage->feature, $group->features)) {
                        $homepages[] = $homepage;
                    }
                }
            }
        }

        // Prepare output
        $this->getState()->template = 'grid';

        // Have we asked for a specific homepage?
        $homepageFilter = $params->getString('homepage');
        if ($homepageFilter !== null) {
            if (array_key_exists($homepageFilter, $homepages)) {
                $this->getState()->recordsTotal = 1;
                $this->getState()->setData([$homepages[$homepageFilter]]);
                return $this->render($request, $response);
            } else {
                throw new NotFoundException(__('Homepage not found'));
            }
        }

        $this->getState()->recordsTotal = count($homepages);
        $this->getState()->setData(array_values($homepages));

        return $this->render($request, $response);
    }

    /**
     * Change my password form
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function editProfileForm(Request $request, Response $response): Response|ResponseInterface
    {
        // TODO Remove later
        $user = $this->getUser();

        $this->getState()->template = 'user-form-edit-profile';
        $this->getState()->setData([
            'user' => $user,
            'data' => [
                'setup' => $this->urlFor($request, 'user.setup.profile'),
                'generate' => $this->urlFor($request, 'user.recovery.generate.profile'),
                'show' => $this->urlFor($request, 'user.recovery.show.profile'),
            ]
        ]);

        return $this->render($request, $response);
    }

    /**
     * Change my Password
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \QRException
     * @throws \RobThree\Auth\TwoFactorAuthException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     */
    public function editProfile(Request $request, Response $response): Response|ResponseInterface
    {
        $user = $this->getUser();

        // get all other values from the form
        $sanitizedParams = $this->getSanitizer($request->getParams());
        $oldPassword = $sanitizedParams->getString('password');
        $newPassword = $sanitizedParams->getString('newPassword');
        $retypeNewPassword = $sanitizedParams->getString('retypeNewPassword');
        $user->email = $this->getTrimmedEmail($sanitizedParams);
        $this->checkEmailNotTaken(
            $user,
            __('This email can\'t be used. Choose another, or ask your administrator.')
        );
        $user->twoFactorTypeId = $sanitizedParams->getInt('twoFactorTypeId');
        $code = $sanitizedParams->getString('code');
        $recoveryCodes = $sanitizedParams->getString('twoFactorRecoveryCodes');

        if ($recoveryCodes != null) {
            $user->twoFactorRecoveryCodes = json_decode($recoveryCodes);
        }

        // What situations do we need to check the old password is correct?
        if ($user->hasPropertyChanged('twoFactorTypeId')
            || ($user->hasPropertyChanged('email') && $user->twoFactorTypeId === 1)
            || ($user->hasPropertyChanged('email') && $user->getOriginalValue('twoFactorTypeId') === 1)
            || $newPassword != null
        ) {
            try {
                $user->checkPassword($oldPassword);
            } catch (AccessDeniedException $exception) {
                throw new InvalidArgumentException(__('Please enter your password'), 'password');
            }
        }

        // check if we have a new password provided, if so check if it was correctly entered
        if ($newPassword != $retypeNewPassword) {
            throw new InvalidArgumentException(__('Passwords do not match'), 'newPassword');
        }

        // check if we have saved secret, for google auth that is done on jQuery side
        if (!isset($user->twoFactorSecret) && $user->twoFactorTypeId === 1) {
            $this->tfaSetup($request, $response);
            $user->twoFactorSecret = $_SESSION['tfaSecret'];
            unset($_SESSION['tfaSecret']);
        }

        // if we are setting up email two factor auth, check if the email is entered on the form as well
        if ($user->twoFactorTypeId === 1 && $user->email == '') {
            throw new InvalidArgumentException(__('Please provide valid email address'), 'email');
        }

        // if we are setting up email two factor auth, check if the sending email address is entered in CMS Settings.
        if ($user->twoFactorTypeId === 1 && $this->getConfig()->getSetting('mail_from') == '') {
            throw new InvalidArgumentException(
                __('Please provide valid sending email address in CMS Settings on Network tab'),
                'mail_from'
            );
        }

        // if we have a new password provided, update the user record
        if ($newPassword != null && $newPassword == $retypeNewPassword) {
            $user->setNewPassword($newPassword, $oldPassword);
            $user->isPasswordChangeRequired = 0;
            $user->save([
                'passwordUpdate' => true
            ]);
            $this->endAccessAfterPasswordChange((int)$user->userId);
        }

        // if we are setting up Google auth, we are expecting a code from the form, validate the code here
        // we want to show QR code and validate the access code also with the previous auth method was set to email
        if ($user->twoFactorTypeId === 2
            && ($user->twoFactorSecret === null || $user->getOriginalValue('twoFactorTypeId') === 1)
        ) {
            if (!isset($code)) {
                throw new InvalidArgumentException(__('Access Code is empty'), 'code');
            }

            $validation = $this->tfaValidate($code, $user);

            if (!$validation) {
                unset($_SESSION['tfaSecret']);
                throw new InvalidArgumentException(__('Access Code is incorrect'), 'code');
            }

            if ($validation) {
                // if access code is correct, we want to set the secret to our user - either from session for new 2FA setup or leave it as it is for user changing from email to google auth
                if (!isset($user->twoFactorSecret)) {
                    $secret = $_SESSION['tfaSecret'];
                } else {
                    $secret = $user->twoFactorSecret;
                }

                $user->twoFactorSecret = $secret;
                unset($_SESSION['tfaSecret']);
            }
        }

        // if the two factor type is set to Off, clear any saved secrets and set the twoFactorTypeId to 0 in database.
        if ($user->twoFactorTypeId == 0) {
            $user->clearTwoFactor();
        }

        $user->save();

        // Return
        $this->getState()->hydrate([
            'message' => __('User Profile Saved'),
            'id' => $user->userId,
            'data' => $user
        ]);

        return $this->render($request, $response);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \QRException
     * @throws \RobThree\Auth\TwoFactorAuthException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function tfaSetup(Request $request, Response $response): Response|ResponseInterface
    {
        $user = $this->getUser();

        $issuerSettings = $this->getConfig()->getSetting('TWOFACTOR_ISSUER');
        $appName = $this->getConfig()->getThemeConfig('app_name');
        $quickChartUrl = $this->getConfig()->getSetting('QUICK_CHART_URL', 'https://quickchart.io');

        if ($issuerSettings !== '') {
            $issuer = $issuerSettings;
        } else {
            $issuer = $appName;
        }

        $tfa = new TwoFactorAuth($issuer, 6, 30, Algorithm::Sha1, new QuickChartQRProvider($quickChartUrl));

        // create two factor secret and store it in user record
        if (!isset($user->twoFactorSecret)) {
            $secret = $tfa->createSecret();
            $_SESSION['tfaSecret'] = $secret;
        } else {
            $secret = $user->twoFactorSecret;
        }

        // generate the QR code to scan, we only show it at first set up and only for Google auth
        $qRUrl = $tfa->getQRCodeImageAsDataUri($user->userName, $secret, 150);

        $this->getState()->setData([
            'qRUrl' => $qRUrl
        ]);

        return $this->render($request, $response);
    }

    /**
     * @param string $code The Code to validate
     * @param $user
     * @return bool
     * @throws \RobThree\Auth\TwoFactorAuthException
     */
    public function tfaValidate($code, $user): bool
    {
        $issuerSettings = $this->getConfig()->getSetting('TWOFACTOR_ISSUER');
        $appName = $this->getConfig()->getThemeConfig('app_name');

        if ($issuerSettings !== '') {
            $issuer = $issuerSettings;
        } else {
            $issuer = $appName;
        }

        $tfa = new TwoFactorAuth($issuer);

        if (isset($_SESSION['tfaSecret'])) {
            // validate the provided two factor code with secret for this user
            $result = $tfa->verifyCode($_SESSION['tfaSecret'], $code, 3);
        } elseif (isset($user->twoFactorSecret)) {
            $result = $tfa->verifyCode($user->twoFactorSecret, $code, 3);
        } else {
            $result = false;
        }

        return $result;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function tfaRecoveryGenerate(Request $request, Response $response): Response|ResponseInterface
    {
        $user = $this->getUser();

        // clear any existing codes when we generate new ones
        $user->twoFactorRecoveryCodes = [];

        $count = 4;
        $codes = [];

        for ($i = 0; $i < $count; $i++) {
            $codes[] = Random::generateString(50);
        }

        $user->twoFactorRecoveryCodes =  $codes;

        $this->getState()->setData([
            'codes' => json_encode($codes, JSON_PRETTY_PRINT)
        ]);

        return $this->render($request, $response);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function tfaRecoveryShow(Request $request, Response $response): Response|ResponseInterface
    {
        $user = $this->getUser();

        $user->twoFactorRecoveryCodes = json_decode($user->twoFactorRecoveryCodes);

        if (isset($_GET['generatedCodes']) && !empty($_GET['generatedCodes'])) {
            $generatedCodes = $_GET['generatedCodes'];
            $user->twoFactorRecoveryCodes = json_encode($generatedCodes);
        }

        $this->getState()->setData([
            'codes' => $user->twoFactorRecoveryCodes
        ]);

        return $this->render($request, $response);
    }

    /**
     * Force change my Password
     * @param Request $request
     * @param Response $response
     * @return \Slim\Http\Response
     * @throws \Xibo\Support\Exception\GeneralException
     */
    public function forceChangePassword(Request $request, Response $response): Response
    {
        $user = $this->getUser();

        // This is only valid if the user has that option set on their account
        if ($user->isPasswordChangeRequired != 1) {
            throw new AccessDeniedException();
        }

        // Save the user
        $sanitizedParams = $this->getSanitizer($request->getParams());
        $newPassword = $sanitizedParams->getString('newPassword');
        $retypeNewPassword = $sanitizedParams->getString('retypeNewPassword');

        if ($newPassword == null || $retypeNewPassword == '') {
            throw new InvalidArgumentException(__('Please enter the password'), 'password');
        }

        if ($newPassword != $retypeNewPassword) {
            throw new InvalidArgumentException(__('Passwords do not match'), 'password');
        }

        // Make sure that the new password doesn't verify against the existing hash
        try {
            $user->checkPassword($newPassword);
            throw new InvalidArgumentException(__('Please choose a new password'), 'password');
        } catch (AccessDeniedException) {
            // This is good, they don't match.
        }

        $user->setNewPassword($newPassword);
        $user->save([
            'passwordUpdate' => true
        ]);

        $user->isPasswordChangeRequired = 0;
        $user->save();

        $this->endAccessAfterPasswordChange((int)$user->userId);

        // Return
        $this->getState()->hydrate([
            'message' => __('Password Changed'),
            'id' => $user->userId,
            'data' => $user
        ]);

        return $this->render($request, $response);
    }

    #[OA\Get(
        path: '/user/permissions/{entity}/{objectId}',
        operationId: 'userPermissionsSearch',
        description: 'Permission data for the Entity and Object Provided.',
        summary: 'Permission Data',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'entity',
        description: 'The Entity',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'objectId',
        description: 'The ID of the Object to return permissions for',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Response(
        response: 200,
        description: 'successful operation',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: '#/components/schemas/Permission')
        )
    )]
    /**
     * @param Request $request
     * @param Response $response
     * @param string $entity
     * @param $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function permissionsGrid(Request $request, Response $response, $entity, $id): Response|ResponseInterface
    {
        // TODO change return when no longer used by old FE.
        $sanitizedParams = $this->getSanitizer($request->getParams());

        // Load our object
        $object = $this->parsePermissionsEntity($entity, $id);

        // Does this user have permission to edit the permissions?!
        if (!$this->getUser()->checkPermissionsModifyable($object)) {
            throw new AccessDeniedException(__('You do not have permission to edit these permissions.'));
        }

        $userPermissionsSortQuery = $this->gridRenderSort(
            $sanitizedParams,
            $this->isJson($request),
            'group'
        );
        $userPermissionsFilterBy = $this->gridRenderFilter([
            'name' => $sanitizedParams->getString('name'),
            'isUserSpecific' => $sanitizedParams->getInt('isUserSpecific')
        ], $sanitizedParams);

        // List of all Groups with a view / edit / delete check box
        $permissions = $this->permissionFactory->getAllByObjectId(
            $this->getUser(),
            $object->permissionsClass(),
            $id,
            $userPermissionsSortQuery,
            $userPermissionsFilterBy
        );

        $this->getState()->template = 'grid';
        $this->getState()->setData($permissions);
        $this->getState()->recordsTotal = $this->permissionFactory->countLast();

        return $this->render($request, $response);
    }


    #[OA\Get(
        path: '/user/permissions/{entity}',
        operationId: 'userPermissionsMultiSearch',
        description: 'Permission data for the multiple Entities and Objects Provided.',
        summary: 'Permission Data',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'entity',
        description: 'The Entity',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'ids',
        description: 'The IDs of the Objects to return permissions for',
        in: 'query',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'successful operation',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: '#/components/schemas/Permission')
        )
    )]
    /**
     * @param Request $request
     * @param Response $response
     * @param string $entities
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function permissionsMultiGrid(Request $request, Response $response, $entity): Response|ResponseInterface
    {
        // TODO change return when no longer used by old FE.
        $sanitizedParams = $this->getSanitizer($request->getParams());

        // Check if the array of ids is passed
        if ($sanitizedParams->getString('ids') == '') {
            throw new InvalidArgumentException(__('The array of ids is empty!'));
        }

        // Get array of ids
        $ids = explode(',', $sanitizedParams->getString('ids'));

        // Array of all the permissions
        $permissions = [];
        $newPermissions = [];
        $objects = [];

        // Load our objects
        for ($i=0; $i < count($ids); $i++) {
            $objectId = $ids[$i];

            $objects[$i] = $this->parsePermissionsEntity($entity, $objectId);

            // Does this user have permission to edit the permissions?!
            if (!$this->getUser()->checkPermissionsModifyable($objects[$i])) {
                throw new AccessDeniedException(__('You do not have permission to edit all the entities permissions.'));
            }

            // List of all Groups with a view / edit / delete check box
            $permissions = array_merge_recursive(
                $permissions,
                $this->permissionFactory->getAllByObjectId(
                    $this->getUser(),
                    $objects[$i]->permissionsClass(),
                    $objectId,
                    $this->gridRenderSort($sanitizedParams),
                    $this->gridRenderFilter(['name' => $sanitizedParams->getString('name')], $sanitizedParams)
                )
            );
        }

        // Change permissions structure to be grouped by user group
        foreach ($permissions as $permission) {
            if (!array_key_exists($permission->groupId, $newPermissions)) {
                $newPermissions[$permission->groupId] = [
                    'groupId' => $permission->groupId,
                    'group' => $permission->group,
                    'isUser' => $permission->isUser,
                    'entity' => $permission->entity,
                    'permissions' => [
                        $permission->objectId => [
                            'permissionId' => $permission->permissionId,
                            'view' => $permission->view,
                            'edit' => $permission->edit,
                            'delete' => $permission->delete
                        ]
                    ]
                ];
            } else {
                $newPermissions[$permission->groupId]['permissions'][$permission->objectId] = [
                    'permissionId' => $permission->permissionId,
                    'view' => $permission->view,
                    'edit' => $permission->edit,
                    'delete' => $permission->delete
                ];
            }
        }

        $this->getState()->template = 'grid';
        $this->getState()->setData($newPermissions);
        $this->getState()->recordsTotal = $this->permissionFactory->countLast();

        return $this->render($request, $response);
    }

    /**
     * Permissions to users for the provided entity
     * @param Request $request
     * @param Response $response
     * @param $entity
     * @param $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function permissionsForm(Request $request, Response $response, $entity, $id): Response|ResponseInterface
    {
        // TODO remove later
        $requestEntity = $entity;

        // Load our object
        $object = $this->parsePermissionsEntity($entity, $id);

        // Does this user have permission to edit the permissions?!
        if (!$this->getUser()->checkPermissionsModifyable($object)) {
            throw new AccessDeniedException(__('You do not have permission to edit these permissions.'));
        }

        $currentPermissions = [];
        foreach ($this->permissionFactory->getAllByObjectId(
            $this->getUser(),
            $object->permissionsClass(),
            $id,
            ['groupId'],
            ['setOnly' => 1]
        ) as $permission) {
            /* @var Permission $permission */
            $currentPermissions[$permission->groupId] = [
                'view' => ($permission->view == null) ? 0 : $permission->view,
                'edit' => ($permission->edit == null) ? 0 : $permission->edit,
                'delete' => ($permission->delete == null) ? 0 : $permission->delete
            ];
        }

        $data = [
            'entity' => $requestEntity,
            'objectId' => $id,
            'permissions' => $currentPermissions,
            'canSetOwner' => $object->canChangeOwner(),
            'object' => $object,
            'objectNameOverride' => $this->getSanitizer($request->getParams())->getString('nameOverride'),
        ];

        $this->getState()->template = 'user-form-permissions';
        $this->getState()->setData($data);

        return $this->render($request, $response);
    }


    /**
     * Permissions to users for the provided entity
     * @param Request $request
     * @param Response $response
     * @param $entity
     * @param $ids
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function permissionsMultiForm(Request $request, Response $response, $entity): Response|ResponseInterface
    {
        // TODO remove later
        $sanitizedParams = $this->getSanitizer($request->getParams());

        // Check if the array of ids is passed
        if ($sanitizedParams->getString('ids') == '') {
            throw new InvalidArgumentException(__('The array of ids is empty!'));
        }

        // Get array of ids
        $ids = $sanitizedParams->getString('ids');

        $data = [
            'entity' => $entity,
            'objectIds' => $ids,
        ];

        $this->getState()->template = 'user-form-multiple-permissions';
        $this->getState()->setData($data);

        return $this->render($request, $response);
    }

    #[OA\Post(
        path: '/user/permissions/{entity}/{objectId}',
        operationId: 'userPermissionsSet',
        description: 'Set Permissions to users/groups for the provided entity.',
        summary: 'Permission Set',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'entity',
        description: 'The Entity',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'objectId',
        description: 'The ID of the Object to set permissions on',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'groupIds',
        description: 'Array of permissions with groupId as the key',
        in: 'query',
        required: true,
        schema: new OA\Schema(items: new OA\Items(type: 'string'), type: 'array')
    )]
    #[OA\Parameter(
        name: 'ownerId',
        description: 'Change the owner of this item. Leave empty to keep the current owner',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Response(response: 204, description: 'successful operation')]
    /**
     * @param Request $request
     * @param Response $response
     * @param string $entity
     * @param int $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws ConfigurationException
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function permissions(
        Request $request,
        Response $response,
        string $entity,
        int $id
    ): Response|ResponseInterface {
        // Load our object
        $object = $this->parsePermissionsEntity($entity, $id);

        // Does this user have permission to edit the permissions?!
        if (!$this->getUser()->checkPermissionsModifyable($object)) {
            throw new AccessDeniedException(__('This object is not shared with you with edit permission'));
        }

        if ($object->permissionsClass() === 'Xibo\Entity\Folder' && $object->getId() === 1) {
            throw new InvalidArgumentException(__('You cannot share the root folder'), 'id');
        }

        if ($object->permissionsClass() === 'Xibo\Entity\Region' && $object->type === 'canvas') {
            throw new InvalidArgumentException(
                __('You cannot share the Canvas on a Layout, share the layout instead.'),
                'type',
            );
        }

        $sanitizedParams = $this->getSanitizer($request->getParams());

        // Never owned by a reserved user. Checked before anything changes.
        if ($sanitizedParams->getInt('ownerId') != 0) {
            $this->userFactory->assertNotReserved($sanitizedParams->getInt('ownerId'));
        }

        // Get all current permissions
        $permissions = $this->permissionFactory->getAllByObjectId($this->getUser(), $object->permissionsClass(), $id);

        // Get the provided permissions
        $groupIds = $sanitizedParams->getArray('groupIds', ['default' => []]);

        // Run the update
        $changes = $this->updatePermissions($permissions, $groupIds);

        // Should we update the owner?
        $newOwnerId = null;
        if ($sanitizedParams->getInt('ownerId') != 0) {
            $ownerId = $sanitizedParams->getInt('ownerId');

            $this->getLog()->debug('Requesting update to a new Owner - id = ' . $ownerId);

            if ($object->canChangeOwner()) {
                $newOwnerId = $ownerId;
                $object->setOwner($ownerId);
                $object->save([
                    'notify' => false,
                    'manageDynamicDisplayLinks' => false,
                    'validate' => false,
                    'recalculateHash' => false
                ]);
            } else {
                throw new ConfigurationException(__('Cannot change owner on this Object'));
            }

            // Nasty handling for ownerId on the Layout
            // ideally we'd remove that column and rely on the campaign ownerId in 1.9 onward
            if ($object->permissionsClass() == 'Xibo\Entity\Campaign') {
                $this->getLog()->debug('Changing owner on child Layout');

                $this->getDispatcher()->dispatch(
                    new LayoutOwnerChangeEvent($object->getId(), $ownerId),
                    LayoutOwnerChangeEvent::$NAME,
                );
            }
        }

        if ($object->permissionsClass() === 'Xibo\Entity\Folder') {
            /** @var $object \Xibo\Entity\Folder */
            $object->managePermissions();
            $this->getDispatcher()->dispatch(
                new FolderTouchEvent($object->getId()),
                FolderTouchEvent::$NAME,
            );
        } else if ($object->permissionsClass() === 'Xibo\Entity\Campaign') {
            // Update any Canvas Regions to have the same permissions.
            $event = new LayoutSharingChangeEvent($object->getId());
            $this->getDispatcher()->dispatch($event, LayoutSharingChangeEvent::$NAME);

            foreach ($event->getCanvasRegionIds() as $canvasRegionId) {
                $this->getLog()->debug('permissions: canvas region detected, cascading permissions');
                $permissions = $this->permissionFactory->getAllByObjectId(
                    $this->getUser(),
                    'Xibo\Entity\Region',
                    $canvasRegionId,
                );
                $this->updatePermissions($permissions, $groupIds);
            }
        } else if ($object->permissionsClass() === 'Xibo\Entity\Region') {
            /** @var $object \Xibo\Entity\Region */
            // The regions own playlist should always have the same permissions.
            $permissions = $this->permissionFactory->getAllByObjectId(
                $this->getUser(),
                'Xibo\Entity\Playlist',
                $object->getPlaylist()->playlistId
            );

            $this->updatePermissions($permissions, $groupIds);
        }

        // Audit what changed on this object (the canvas regions and playlists above follow it).
        if (count($changes) > 0 || $newOwnerId !== null) {
            $this->getLog()->audit('Permission', $id, 'Sharing changed', array_filter([
                'entity' => $object->permissionsClass(),
                'objectId' => $id,
                'groups' => $changes,
                'ownerId' => $newOwnerId,
            ], fn ($value) => $value !== null && $value !== []));
        }

        // Return
        return $response->withStatus(204);
    }


    #[OA\Post(
        path: '/user/permissions/{entity}/multiple',
        operationId: 'userPermissionsMultiSet',
        description: 'Set Permissions to users/groups for multiple provided entities.',
        summary: 'Multiple Permission Set',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'entity',
        description: 'The Entity type',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'ids',
        description: 'Array of object IDs',
        in: 'query',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'groupIds',
        description: 'Array of permissions with groupId as the key',
        in: 'query',
        required: true,
        schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string'))
    )]
    #[OA\Parameter(
        name: 'ownerId',
        description: 'Change the owner of this item. Leave empty to keep the current owner',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Response(response: 204, description: 'successful operation')]
    /**
     * @param Request $request
     * @param Response $response
     * @param string $entity
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws ConfigurationException
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function permissionsMulti(Request $request, Response $response, string $entity): Response|ResponseInterface
    {
        $sanitizedParams = $this->getSanitizer($request->getParams());

        // Get array of ids
        $ids = ($sanitizedParams->getString('ids') != '')
            ? explode(',', $sanitizedParams->getString('ids'))
            : [];

        // Check if the array of ids is passed
        if (count($ids) == 0) {
            throw new InvalidArgumentException(__('The array of ids is empty!'));
        }

        // Set permissions for all the object ids, one by one
        foreach ($ids as $id) {
            $this->permissions($request, $response, $entity, $id);
        }

        // Return
        $this->getState()->hydrate([
            'httpCode' => 204,
            'message' => __('Share option Updated')
        ]);

        return $this->render($request, $response);
    }

    /**
     * Parse the Permissions Entity
     * @param string $entity
     * @param int $objectId
     * @throws InvalidArgumentException
     */
    private function parsePermissionsEntity(string $entity, int $objectId)
    {
        if ($entity == '') {
            throw new InvalidArgumentException(__('Sharing requested without an entity'));
        }

        if ($objectId == 0) {
            throw new InvalidArgumentException(__('Sharing form requested without an object'));
        }

        /** @var ParsePermissionEntityEvent $event */
        $event = $this->getDispatcher()->dispatch(
            new ParsePermissionEntityEvent($entity, $objectId),
            ParsePermissionEntityEvent::$NAME . lcfirst($entity)
        );

        return $event->getObject();
    }

    /**
     * Updates a set of permissions from a set of groupIds
     * @param Permission[] $permissions
     * @param array $groupIds
     * @return array the groups whose permissions changed, with what they are now
     */
    private function updatePermissions(array $permissions, array $groupIds): array
    {
        $changes = [];

        $this->getLog()->debug(
            sprintf(
                'Received Permissions Array to update: %s',
                var_export($groupIds, true)
            )
        );

        // List of groupIds with view, edit and del assignments
        foreach ($permissions as $row) {
            // Check and see what permissions we have been provided for this selection
            // If all permissions are 0, then the record is deleted
            if (is_array($groupIds)) {
                if (array_key_exists($row->groupId, $groupIds)) {
                    $before = ['view' => $row->view, 'edit' => $row->edit, 'delete' => $row->delete];

                    if (array_key_exists('view', $groupIds[$row->groupId])) {
                        $row->view = $groupIds[$row->groupId]['view'];
                    }

                    if (array_key_exists('edit', $groupIds[$row->groupId])) {
                        $row->edit = $groupIds[$row->groupId]['edit'];
                    }

                    if (array_key_exists('delete', $groupIds[$row->groupId])) {
                        $row->delete = $groupIds[$row->groupId]['delete'];
                    }

                    if ((int)$row->view !== (int)$before['view']
                        || (int)$row->edit !== (int)$before['edit']
                        || (int)$row->delete !== (int)$before['delete']
                    ) {
                        $changes[] = [
                            'groupId' => (int)$row->groupId,
                            'group' => $row->group,
                            'isUser' => (int)$row->isUser,
                            'view' => (int)$row->view,
                            'edit' => (int)$row->edit,
                            'delete' => (int)$row->delete,
                        ];
                    }

                    $row->save();
                }
            }
        }

        return $changes;
    }

    /**
     * User Applications
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function myApplications(Request $request, Response $response): Response|ResponseInterface
    {
        // TODO Remove later
        $this->getState()->template = 'user-applications-form';
        $this->getState()->setData([
            'applications' => $this->applicationFactory->getAuthorisedByUserId($this->getUser()->userId),
        ]);

        return $this->render($request, $response);
    }

    #[OA\Get(
        path: '/user/pref',
        operationId: 'userPrefGet',
        description: 'User preferences for non-state information, such as Layout designer zoom levels',
        summary: 'Retrieve User Preferences',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'preference',
        description: 'An optional preference',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'successful response',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: '#/components/schemas/UserOption')
        )
    )]
    /**
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function pref(Request $request, Response $response): Response|ResponseInterface
    {
        $requestedPreference =  $request->getQueryParam('preference');

        if (!empty($requestedPreference)) {
            try {
                $option = $this->getUser()->getOption($requestedPreference);
            } catch (NotFoundException $exception) {
                $option = [];
            }
            $this->getState()->setData($option);
        } else {
            $this->getState()->setData($this->getUser()->getUserOptions());
        }

        return $this->render($request, $response);
    }

    #[OA\Post(
        path: '/user/pref',
        operationId: 'userPrefEdit',
        description: 'Save User preferences for non-state information, such as Layout designer zoom levels',
        summary: 'Save User Preferences',
        tags: ['user']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/json',
            schema: new OA\Schema(
                required: ['preference'],
                properties: [
                    new OA\Property(
                        property: 'preference',
                        type: 'array',
                        items: new OA\Items(ref: '#/components/schemas/UserOption')
                    )
                ]
            )
        )
    )]
    #[OA\Response(response: 204, description: 'successful operation')]
    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     */
    public function prefEdit(Request $request, Response $response): Response
    {
        $parsedRequest = $this->getSanitizer($request->getParsedBody());

        // Update this user preference with the preference array
        $i = 0;
        foreach ($parsedRequest->getArray('preference') as $pref) {
            $i++;

            $sanitizedPref = $this->getSanitizer($pref);

            $option = $sanitizedPref->getString('option');
            $value = $sanitizedPref->getString('value');

            $this->getUser()->setOptionValue($option, $value);
        }

        if ($i > 0) {
            $this->getUser()->save();
        }

        // Return
        $this->getState()->hydrate([
            'httpStatus' => 204,
            'message' => ($i == 1) ? __('Updated Preference') : __('Updated Preferences')
        ]);

        return $this->render($request, $response);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @param int $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     * @throws \Xibo\Support\Exception\NotFoundException
     */
    public function assignUserGroup(Request $request, Response $response, int $id): Response|ResponseInterface
    {
        $user = $this->userFactory->getById($id);

        // A reserved user can't be managed here.
        $this->userFactory->assertNotReserved((int)$user->userId);

        if (!$this->getUser()->checkEditable($user)) {
            throw new AccessDeniedException();
        }

        $sanitizedParams = $this->getSanitizer($request->getParams());

        // A reserved user's own group can't be managed here. Checked before anything changes.
        foreach (array_merge(
            $sanitizedParams->getIntArray('userGroupId', ['default' => []]),
            $sanitizedParams->getIntArray('unassignUserGroupId', ['default' => []])
        ) as $userGroupId) {
            if ($this->userFactory->isReservedUserGroup((int)$userGroupId)) {
                throw new NotFoundException(__('Group not found'));
            }
        }

        // Go through each ID to assign
        foreach ($sanitizedParams->getIntArray('userGroupId', ['default' => []]) as $userGroupId) {
            $userGroup = $this->userGroupFactory->getById($userGroupId);

            if (!$this->getUser()->checkEditable($userGroup)) {
                throw new AccessDeniedException(__('Access Denied to UserGroup'));
            }

            $userGroup->assignUser($user);
            $userGroup->save(['validate' => false]);
        }

        // Have we been provided with unassign id's as well?
        foreach ($sanitizedParams->getIntArray('unassignUserGroupId', ['default' => []]) as $userGroupId) {
            $userGroup = $this->userGroupFactory->getById($userGroupId);

            if (!$this->getUser()->checkEditable($userGroup)) {
                throw new AccessDeniedException(__('Access Denied to UserGroup'));
            }

            $userGroup->unassignUser($user);
            $userGroup->save(['validate' => false]);
        }

        // Return
        return $response->withStatus(204);
    }

    /**
     * Update the User Welcome Tutorial to Seen
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     */
    public function userWelcomeSetUnSeen(Request $request, Response $response): Response|ResponseInterface
    {
        // Whether they have seen the welcome is theirs: not changed by someone else making the request as them.
        if ($request->getAttribute(Actions::ON_BEHALF_OF_USER) === true) {
            return $response->withStatus(204);
        }

        $this->getUser()->newUserWizard = 0;
        $this->getUser()->save(['validate' => false]);

        // Return
        return $response->withStatus(204);
    }

    /**
     * Update the User Welcome Tutorial to Seen
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     */
    public function userWelcomeSetSeen(Request $request, Response $response): Response|ResponseInterface
    {
        // Whether they have seen the welcome is theirs: not changed by someone else making the request as them.
        if ($request->getAttribute(Actions::ON_BEHALF_OF_USER) === true) {
            return $response->withStatus(204);
        }

        $this->getUser()->newUserWizard = 1;
        $this->getUser()->save(['validate' => false]);

        // Return
        return $response->withStatus(204);
    }

    /**
     * Preferences Form
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     */
    public function preferencesForm(Request $request, Response $response): Response|ResponseInterface
    {
        // TODO Remove later
        $this->getState()->template = 'user-form-preferences';

        return $this->render($request, $response);
    }

    #[OA\Put(
        path: '/user/pref',
        operationId: 'userPrefEditFromForm',
        description: 'Save User preferences from the Preferences form.',
        summary: 'Save User Preferences',
        tags: ['user']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/x-www-form-urlencoded',
            schema: new OA\Schema(
                properties: [
                    new OA\Property(property: 'useLibraryDuration', type: 'integer'),
                    new OA\Property(property: 'showThumbnailColumn', type: 'integer'),
                    new OA\Property(property: 'rememberFolderTreeStateGlobally', type: 'integer')
                ]
            )
        )
    )]
    #[OA\Response(response: 204, description: 'successful operation')]
    /**
     * @param Request $request
     * @param Response $response
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws InvalidArgumentException
     * @throws \Xibo\Support\Exception\ControllerNotImplemented
     * @throws \Xibo\Support\Exception\DuplicateEntityException
     */
    public function prefEditFromForm(Request $request, Response $response): Response|ResponseInterface
    {
        $parsedParams = $this->getSanitizer($request->getParams());

        $this->getUser()->setOptionValue(
            'useLibraryDuration',
            $parsedParams->getCheckbox('useLibraryDuration')
        );
        $this->getUser()->setOptionValue(
            'showThumbnailColumn',
            $parsedParams->getCheckbox('showThumbnailColumn')
        );
        $this->getUser()->setOptionValue(
            'rememberFolderTreeStateGlobally',
            $parsedParams->getCheckbox('rememberFolderTreeStateGlobally')
        );

        // Clear auto submits?
        if ($parsedParams->getCheckbox('autoSubmitClearAll', ['checkboxReturnInteger' => false])) {
            $this->getUser()->removeOptionByPrefix('autoSubmit.');
        }

        $this->getUser()->save();

        // Return
        return $response->withStatus(204);
    }

    /**
     * Set home folder form
     * @param Request $request
     * @param Response $response
     * @param $id
     * @return ResponseInterface|Response
     * @throws GeneralException
     * @throws \Xibo\Support\Exception\GeneralException
     */
    public function setHomeFolder(Request $request, Response $response, $id): Response|ResponseInterface
    {
        $user = $this->userFactory->getById($id);

        // A reserved user can't be managed here.
        $this->userFactory->assertNotReserved((int)$user->userId);
        $user->setChildAclDependencies($this->userGroupFactory);

        if (!$this->getUser()->checkEditable($user)) {
            throw new AccessDeniedException();
        }

        if (!$this->getUser()->featureEnabled('folder.userHome')) {
            throw new AccessDeniedException();
        }

        $sanitizedParams = $this->getSanitizer($request->getParams());

        // Build a user entity and save it
        $user->setChildAclDependencies($this->userGroupFactory);
        $user->load();
        $user->homeFolderId = $sanitizedParams->getInt('homeFolderId');
        $user->save();

        // Return
        $this->getState()->hydrate([
            'message' => sprintf(__('Edited %s'), $user->userName),
            'id' => $user->userId,
            'data' => $user
        ]);

        return $this->render($request, $response);
    }

    /**
     * Get user features
     * @return array
     */
    private function getUserFeatures(): array
    {
        return array_map(function ($feature) {
            return $this->getUser()->featureEnabled($feature);
        }, $this->userGroupFactory->getFeatures());
    }

    /**
     * Get the user filters
     * @param $sanitizedParams
     * @return array
     */
    private function getUserFilters($sanitizedParams): array
    {
        return $this->gridRenderFilter([
            'userId' => $sanitizedParams->getInt('userId'),
            'userTypeId' => $sanitizedParams->getInt('userTypeId'),
            'userName' => $sanitizedParams->getString('userName'),
            'firstName' => $sanitizedParams->getString('firstName'),
            'lastName' => $sanitizedParams->getString('lastName'),
            'useRegexForName' => $sanitizedParams->getCheckbox('useRegexForName'),
            'retired' => $sanitizedParams->getInt('retired'),
            'logicalOperatorName' => $sanitizedParams->getString('logicalOperatorName'),
            'userGroupIdMembers' => $sanitizedParams->getInt('userGroupIdMembers'),
        ], $sanitizedParams);
    }

    /**
     * Decorate user properties
     * @param $user
     * @throws InvalidArgumentException
     */
    private function decorateUserProperties($user): void
    {
        $user->setUnmatchedProperty('libraryQuotaFormatted', ByteFormatter::format($user->libraryQuota * 1024));

        $user->loggedIn = $this->sessionFactory->getActiveSessionsForUser($user->userId);

        $this->getLog()->debug('Logged in status for user ID ' . $user->userId . ' with name ' .
            $user->userName . ' is ' . $user->loggedIn);

        // Set some text for the display status
        $user->setUnmatchedProperty('twoFactorDescription', $this->getTwoFactorDescription($user->twoFactorTypeId));

        // Deal with the home page
        try {
            $user->setUnmatchedProperty(
                'homePage',
                $this->userGroupFactory->getHomepageByName($user->homePageId)->title
            );
        } catch (NotFoundException $exception) {
            $this->getLog()->error(
                'User has homepage which does not exist. userId: ' . $user->userId .
                ', homepage: ' . $user->homePageId
            );
            $user->setUnmatchedProperty('homePage', __('Unknown homepage, please edit to update.'));
        }

        // Set the home folder
        $user->setUnmatchedProperty('homeFolder', $user->getUnmatchedProperty('homeFolder', '/'));

        $user->setUnmatchedProperty('isSuperAdmin', $user->isSuperAdmin());

        $user->setUnmatchedProperty('userPermissions', $this->getUser()->getPermission($user));
    }

    /**
     * Get the two factor description
     * @param $twoFactorTypeId
     * @return string
     */
    private function getTwoFactorDescription($twoFactorTypeId): string
    {
        return match ($twoFactorTypeId) {
            1 => __('Email'),
            2 => __('Google Authenticator'),
            default => __('Disabled'),
        };
    }

    #[OA\Get(
        path: '/user/{id}/applications',
        operationId: 'userApplicationsGrid',
        description: 'Get authorized applications for a specific user',
        summary: 'User Applications',
        tags: ['user']
    )]
    #[OA\Parameter(
        name: 'id',
        description: 'The user ID',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Response(
        response: 200,
        description: 'successful operation'
    )]
    /**
     * @param Request $request
     * @param Response $response
     * @param int $id
     * @return ResponseInterface|Response
     * @throws AccessDeniedException
     */
    public function applicationsGrid(Request $request, Response $response, int $id): Response|ResponseInterface
    {
        // TODO change return when no longer used by old FE.
        $user = $this->userFactory->getById($id);

        if ($this->getUser()->userId !== $user->userId && !$this->getUser()->checkEditable($user)) {
            throw new AccessDeniedException();
        }

        $applications = $this->applicationFactory->getAuthorisedByUserId($user->userId);

        $this->getState()->template = 'grid';
        $this->getState()->recordsTotal = count($applications);
        $this->getState()->setData($applications);

        return $this->render($request, $response);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response|ResponseInterface
     * @throws NotFoundException
     */
    public function getUserTypes(Request $request, Response $response): Response|ResponseInterface
    {
        $userTypes = ($this->getUser()->isSuperAdmin())
            ? $this->userTypeFactory->getAllRoles()
            : $this->userTypeFactory->getNonAdminRoles();

        return $response
            ->withStatus(200)
            ->withJson($userTypes);
    }

    /**
     * Refuse a new or changed username that isn't letters, numbers, dots, dashes or underscores,
     * so it can't be confused with an email at login. Existing usernames can still be saved.
     * @throws InvalidArgumentException
     */
    private function checkUserNameAllowed(\Xibo\Entity\User $user): void
    {
        $original = (string)$user->getOriginalValue('userName');
        if ($user->userId !== null && strtolower($original) === strtolower((string)$user->userName)) {
            return;
        }

        if (!\Respect\Validation\Validator::alnum('_.-')->length(1, 50)->validate($user->userName)) {
            throw new InvalidArgumentException(
                __('User name must be 1 to 50 letters, numbers, dots, dashes or underscores.'),
                'userName'
            );
        }
    }

    private function getTrimmedEmail(\Xibo\Support\Sanitizer\SanitizerInterface $sanitizedParams): ?string
    {
        $email = $sanitizedParams->getString('email');

        return $email === null ? null : trim($email);
    }

    /**
     * Refuse a new or changed email another user already has. Existing duplicates can still be saved.
     * @throws InvalidArgumentException
     */
    private function checkEmailNotTaken(\Xibo\Entity\User $user, string $message): void
    {
        if (empty($user->email)) {
            return;
        }

        $original = strtolower(trim((string)$user->getOriginalValue('email')));
        if ($user->userId !== null && $original === strtolower($user->email)) {
            return;
        }

        if ($this->userFactory->isEmailUsedByOtherUser($user->email, $user->userId)) {
            throw new InvalidArgumentException($message, 'email');
        }
    }
}
