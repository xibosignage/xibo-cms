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

import { useQueryClient } from '@tanstack/react-query';
import { Search, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router-dom';

import type { ModalType } from './DisplaysConfig';
import {
  getDisplayColumns,
  getBulkActions,
  INITIAL_FILTER_STATE,
  type DisplayFilterInput,
} from './DisplaysConfig';
import DisplayMap from './components/DisplayMap';
import DisplayScreenshotPreviewer from './components/DisplayScreenshotPreviewer';
import { DisplayModals } from './components/DisplaysModals';
import { useDisplaysActions } from './hooks/useDisplaysActions';
import { useDisplaysData } from './hooks/useDisplaysData';
import { useDisplaysFilterOptions } from './hooks/useDisplaysFilterOptions';

import Button from '@/components/ui/Button';
import FilterButton from '@/components/ui/FilterButton';
import FilterInputs from '@/components/ui/FilterInputs';
import FolderActionModals from '@/components/ui/FolderActionModals';
import FolderBreadcrumb from '@/components/ui/FolderBreadCrumb';
import FolderSidebar from '@/components/ui/FolderSidebar';
import QueryStatusBanner from '@/components/ui/QueryStatusBanner';
import TabNav from '@/components/ui/TabNav';
import { DataMap } from '@/components/ui/table/DataMap';
import { DataTable } from '@/components/ui/table/DataTable';
import { AUTO_SUBMIT_FORMS } from '@/constants/autoSubmitForms';
import { useUserContext } from '@/context/UserContext';
import { useAutoSubmit } from '@/hooks/useAutoSubmit';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useFilteredTabs } from '@/hooks/useFilteredTabs';
import { useFolderActions } from '@/hooks/useFolderActions';
import { useFolderTreeVisible } from '@/hooks/useFolderTreeVisible';
import { usePermissions } from '@/hooks/usePermissions';
import { useSelectionState } from '@/hooks/useSelectionState';
import { useTableState } from '@/hooks/useTableState';
import type { Display } from '@/types/display';
import type { Tag } from '@/types/tag';
import { countActiveFilters } from '@/utils/filters';
import { filterByPermission, hasFeature } from '@/utils/permissions';
import { isPreferenceEnabled } from '@/utils/preferences';
import { toggleTag } from '@/utils/tags';

export default function Displays() {
  const { t } = useTranslation();
  const { formatDateTime } = useDateFormatter();
  const { user } = useUserContext();
  const queryClient = useQueryClient();
  const canViewFolders = usePermissions()?.canViewFolders;
  const canSchedule = hasFeature(user, 'schedule.add');
  const canModify = hasFeature(user, 'displays.modify');
  const canAdd = hasFeature(user, 'displays.add');
  const canTag = hasFeature(user, 'tag.tagging');
  const canLimitedView =
    hasFeature(user, 'displays.limitedView') || hasFeature(user, 'displaygroup.limitedView');
  const canCommandView = hasFeature(user, 'command.view');
  const canDisplayGroupModify = hasFeature(user, 'displaygroup.modify');
  const canDisplayGroupView = hasFeature(user, 'displaygroup.view');
  const canViewLayout = hasFeature(user, 'layout.view');
  const scheduleWithView = Number(user?.settings?.SCHEDULE_WITH_VIEW_PERMISSION) === 1;
  const isSuperAdmin = user?.userTypeId === 1;
  const homeFolderId = user?.homeFolderId ?? 1;

  const {
    pagination,
    setPagination,
    sorting,
    setSorting,
    columnVisibility,
    setColumnVisibility,
    viewMode,
    setViewMode,
    globalFilter,
    debouncedFilter,
    setGlobalFilter,
    filterInputs,
    setFilterInputs,
    folderId: selectedFolderId,
    setFolderId: setSelectedFolderId,
    isHydrated,
  } = useTableState<DisplayFilterInput>('displays_page', {
    pagination: { pageIndex: 0, pageSize: 10 },
    sorting: [],
    columnVisibility: {
      displayId: true,
      display: true,
      mediaInventoryStatus: true,
      clientType: true,
      clientAddress: true,
      licensed: true,
      loggedIn: true,
      currentLayout: true,
      deviceName: false,
      address: false,
      storageAvailableSpace: false,
      storageTotalSpace: false,
      storageFree: false,
      description: false,
      orientation: false,
      resolution: false,
      tags: false,
      defaultLayout: false,
      incSchedule: false,
      emailAlert: false,
      lastAccessed: false,
      displayProfile: false,
      clientVersion: false,
      isPlayerSupported: false,
      macAddress: false,
      timeZone: false,
      languages: false,
      latitude: false,
      longitude: false,
      screenShotRequested: false,
      thumbnail: false,
      cmsTransfer: false,
      bandwidthLimit: false,
      lastCommandSuccess: false,
      xmrRegistered: false,
      commercialLicence: false,
      remote: false,
      groupsWithPermissionsList: false,
      screenSize: false,
      isMobile: false,
      isOutdoor: false,
      ref1: false,
      ref2: false,
      ref3: false,
      ref4: false,
      ref5: false,
      customId: false,
      costPerPlay: false,
      impressionsPerPlay: false,
      createdDt: false,
      modifiedDt: false,
      countFaults: false,
      osVersion: false,
      osSdk: false,
      manufacturer: false,
      brand: false,
      model: false,
    },
    viewMode: 'table',
    globalFilter: '',
    filterInputs: INITIAL_FILTER_STATE,
    folderId: canViewFolders ? homeFolderId : null,
  });
  const { isFolderTreeVisible, isFolderTreeStatePending, setFolderTreeVisible } =
    useFolderTreeVisible('displays_page');

  const [folderRefreshTrigger, setFolderRefreshTrigger] = useState(0);
  const [openFilter, setOpenFilter] = useState(false);

  const [activeModal, setActiveModal] = useState<ModalType | null>(null);
  const [itemsToDelete, setItemsToDelete] = useState<Display[]>([]);
  const [itemsToMove, setItemsToMove] = useState<Display[]>([]);
  const [addDisplayPrefill, setAddDisplayPrefill] = useState<{
    code: string;
    displayName: string;
  } | null>(null);
  const [bulkActionItems, setBulkActionItems] = useState<Display[]>([]);
  const [selectedDisplayId, setSelectedDisplayId] = useState<number | null>(null);
  const [actionDisplay, setActionDisplay] = useState<Display | null>(null);
  const [shareEntityIds, setShareEntityIds] = useState<number | number[] | null>(null);
  const [previewDisplay, setPreviewDisplay] = useState<Display | null>(null);

  const openModal = (name: ModalType) => setActiveModal(name);
  const closeModal = () => setActiveModal(null);

  const [searchParams, setSearchParams] = useSearchParams();

  const handleFolderChange = (folder: { id: number | null; text: string | '' }) => {
    setSelectedFolderId(folder.id);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
    setRowSelection({});
  };

  const folderActions = useFolderActions({
    onSuccess: (targetFolder) => {
      setFolderRefreshTrigger((prev) => prev + 1);
      if (targetFolder?.id === -1) {
        targetFolder.id = homeFolderId;
      }
      if (targetFolder) {
        handleFolderChange({ id: targetFolder.id, text: targetFolder.text });
      } else {
        handleRefresh();
      }
    },
  });

  const {
    data: queryData,
    isFetching,
    isError,
    isPaused,
    error: queryError,
  } = useDisplaysData({
    pagination,
    sorting,
    filter: debouncedFilter,
    advancedFilters: filterInputs,
    folderId: canViewFolders ? selectedFolderId : null,
    enabled: isHydrated,
  });

  const data = queryData?.rows;
  const pageCount = Math.ceil((queryData?.totalCount || 0) / pagination.pageSize);
  const error = isError && queryError instanceof Error ? queryError.message : '';
  const displayList = data ?? [];

  const {
    rowSelection,
    setRowSelection,
    onRowSelectionChange: handleRowSelectionChange,
    getRowId,
    getAllSelectedItems,
  } = useSelectionState<Display>({
    list: displayList,
    getRowId: (row) => row.displayId.toString(),
  });

  const selectedDisplay = displayList.find((d) => d.displayId === selectedDisplayId) ?? null;

  const handleRefresh = () => queryClient.invalidateQueries({ queryKey: ['display'] });

  const {
    isDeleting,
    deleteError,
    setDeleteError,
    confirmDelete,
    confirmAuthorise,
    handleConfirmMove,
    isMoving,
    isActionPending,
    actionError,
    setActionError,
    confirmCheckLicence,
    confirmRequestScreenShot,
    confirmCollectNow,
    confirmWakeOnLan,
    confirmPurgeAll,
    confirmTriggerWebhook,
    confirmSetDefaultLayout,
    confirmMoveCms,
    confirmMoveCmsCancel,
    confirmSetBandwidth,
    confirmBulkAuthorise,
    confirmBulkCheckLicence,
    confirmBulkRequestScreenShot,
    confirmBulkCollectNow,
    confirmBulkTriggerWebhook,
    confirmBulkSetDefaultLayout,
    confirmSendCommand,
    confirmBulkMoveCms,
    handleJumpToScheduledLayouts,
  } = useDisplaysActions({
    t,
    handleRefresh,
    closeModal,
    setRowSelection,
    showThumbnailColumn: isPreferenceEnabled(user?.settings?.showThumbnailColumn, true),
    revealThumbnailColumns: () =>
      setColumnVisibility((prev) => ({ ...prev, screenShotRequested: true, thumbnail: true })),
  });

  const { guard } = useAutoSubmit();

  const openActionModal = (display: Display, modal: ModalType) => {
    setActionDisplay(display);
    setActionError(null);
    openModal(modal);
  };

  // A deep link opens Add Display: ?addCode= (e.g. a scanned QR code) with the code already
  // filled in, or ?add=1 with nothing filled in. Users who can't add displays just land on the page.
  useEffect(() => {
    const code = searchParams.get('addCode');

    if (!code && searchParams.get('add') !== '1') {
      return;
    }

    if (canAdd) {
      if (code) {
        setAddDisplayPrefill({ code, displayName: searchParams.get('displayName') ?? '' });
      }
      openModal('add');
    }

    // Drop the params so refreshing the page does not reopen the modal.
    setSearchParams({}, { replace: true });
  }, []);

  /**
   * Open Manage Display for a display that has just connected.
   */
  const manageNewDisplay = (display: Display) => {
    setAddDisplayPrefill(null);
    setActionDisplay(display);
    setActionError(null);
    openModal('manage');
  };

  const handleDelete = (id: number) => {
    const display = displayList.find((d) => d.displayId === id);
    if (!display) {
      return;
    }
    setItemsToDelete([display]);
    setDeleteError(null);
    openModal('delete');
  };

  const openEditModal = (display: Display) => {
    setSelectedDisplayId(display.displayId);
    openModal('edit');
  };

  const openShareModal = (displayGroupId: number) => {
    setShareEntityIds(displayGroupId);
    openModal('share');
  };

  const handleResetFilters = () => {
    setFilterInputs(INITIAL_FILTER_STATE);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const handleTagClick = (tag: Tag) => {
    setFilterInputs((prev) => ({ ...prev, tags: toggleTag(prev.tags, tag) }));
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const columns = getDisplayColumns({
    t,
    canModify,
    canAdd,
    canTag,
    canUserShare: hasFeature(user, 'user.sharing'),
    canLimitedView,
    canCommandView,
    canDisplayGroupModify,
    canDisplayGroupView,
    canViewLayout,
    scheduleWithView,
    isSuperAdmin,
    onDelete: handleDelete,
    openEditModal,
    openMoveModal: canViewFolders
      ? (display) => {
          setItemsToMove([display] as Display[]);
          openModal('move');
        }
      : undefined,
    openShareModal,
    onAuthorise: (display) =>
      guard(
        AUTO_SUBMIT_FORMS.displayAuthorise,
        () => confirmAuthorise(display, { notifyOnError: true }),
        () => openActionModal(display, 'authorise'),
      ),
    onManage: (display) => openActionModal(display, 'manage'),
    onCheckLicence: (display) =>
      guard(
        AUTO_SUBMIT_FORMS.displayLicenceCheck,
        () => confirmCheckLicence(display, { notifyOnError: true }),
        () => openActionModal(display, 'checkLicence'),
      ),
    onRequestScreenShot: (display) =>
      guard(
        AUTO_SUBMIT_FORMS.displayRequestScreenshot,
        () => confirmRequestScreenShot(display, { notifyOnError: true }),
        () => openActionModal(display, 'requestScreenShot'),
      ),
    onCollectNow: (display) =>
      guard(
        AUTO_SUBMIT_FORMS.displayGroupCollectNow,
        () => confirmCollectNow(display, { notifyOnError: true }),
        () => openActionModal(display, 'collectNow'),
      ),
    onWakeOnLan: (display) => openActionModal(display, 'wakeOnLan'),
    onPurgeAll: (display) => openActionModal(display, 'purgeAll'),
    onTriggerWebhook: (display) => openActionModal(display, 'triggerWebhook'),
    onSetDefaultLayout: (display) => openActionModal(display, 'defaultLayout'),
    onMoveCms: (display) => openActionModal(display, 'moveCms'),
    onMoveCmsCancel: (display) => openActionModal(display, 'moveCmsCancel'),
    onAddToGroup: (display) => openActionModal(display, 'manageGroups'),
    onAssignLayouts: (display) => openActionModal(display, 'assignLayout'),
    onAssignFiles: (display) => openActionModal(display, 'assignMedia'),
    onSendCommand: (display) => openActionModal(display, 'sendCommand'),
    onJumpToScheduledLayouts: handleJumpToScheduledLayouts,
    onSchedule: canSchedule ? (display) => openActionModal(display, 'schedule') : undefined,
    onPreviewScreenshot: (display) => setPreviewDisplay(display),
    formatDateTime,
    onTagClick: handleTagClick,
    selectedTagIds: (filterInputs.tags ?? []).map((tag) => tag.tagId),
  });

  const openBulkModal = (
    modal: ModalType,
    checkFn?: (item: Display) => boolean | number | undefined,
  ) => {
    const allItems = getAllSelectedItems();
    const permittedItems = checkFn ? filterByPermission(allItems, checkFn, t, t('edit')) : allItems;
    if (permittedItems.length === 0) {
      return;
    }
    setBulkActionItems(permittedItems);
    setActionError(null);
    openModal(modal);
  };

  const canEdit = (item: Display) => item.userPermissions?.edit;
  const canGroupAction = (item: Display) => item.userPermissions?.edit || canLimitedView;

  const bulkActions = getBulkActions({
    t,
    canModify,
    canAdd,
    canDisplayGroupModify,
    canDisplayGroupView,
    canCommandView,
    onDelete: () => {
      const permittedItems = filterByPermission(
        getAllSelectedItems(),
        (item) => item.userPermissions?.delete,
        t,
        t('delete'),
      );
      if (permittedItems.length === 0) {
        return;
      }
      setItemsToDelete(permittedItems);
      setDeleteError(null);
      openModal('delete');
    },
    onMove: canViewFolders
      ? () => {
          const permittedItems = filterByPermission(getAllSelectedItems(), canEdit, t, t('move'));
          if (permittedItems.length === 0) {
            return;
          }
          setItemsToMove(permittedItems);
          openModal('move');
        }
      : undefined,
    onShare: hasFeature(user, 'user.sharing')
      ? () => {
          const permittedItems = filterByPermission(
            getAllSelectedItems(),
            (item) => item.userPermissions?.modifyPermissions,
            t,
            t('share'),
          );
          if (permittedItems.length === 0) {
            return;
          }
          setShareEntityIds(permittedItems.map((i) => i.displayGroupId));
          openModal('share');
        }
      : undefined,
    onBulkAuthorise: () => openBulkModal('bulkAuthorise', canEdit),
    onBulkSetDefaultLayout: () => openBulkModal('bulkDefaultLayout', canEdit),
    onBulkCheckLicence: () => openBulkModal('bulkCheckLicence'),
    onBulkRequestScreenShot: () => openBulkModal('bulkRequestScreenShot'),
    onBulkCollectNow: () => openBulkModal('bulkCollectNow', canGroupAction),
    onBulkTriggerWebhook: () => openBulkModal('bulkTriggerWebhook', canEdit),
    onSetBandwidth: () => openBulkModal('setBandwidth', canEdit),
    onBulkSendCommand: () => openBulkModal('bulkSendCommand', canGroupAction),
    onBulkMoveCms: () => openBulkModal('bulkMoveCms', canEdit),
    onEditTags: canTag ? () => openBulkModal('editTagsMultiple', canEdit) : undefined,
  });

  const { filterOptions } = useDisplaysFilterOptions(t, canTag);
  const libraryTabs = useFilteredTabs('displays');

  const activeFilterCount = countActiveFilters(filterInputs, INITIAL_FILTER_STATE, filterOptions);

  return (
    <section className="flex h-full w-full min-h-0 relative outline-none overflow-hidden">
      {canViewFolders && !isFolderTreeStatePending && (
        <FolderSidebar
          isOpen={isFolderTreeVisible}
          selectedFolderId={selectedFolderId}
          onSelect={handleFolderChange}
          onClose={() => setFolderTreeVisible(false)}
          onAction={folderActions.openAction}
          refreshTrigger={folderRefreshTrigger}
        />
      )}

      <div className="flex-1 flex flex-col min-h-0 min-w-0 px-5 pb-5">
        <div className="flex flex-row justify-between py-4 items-center gap-4">
          <TabNav activeTab="Displays" navigation={libraryTabs} />
          <div className="flex items-center gap-2 md:mb-0">
            {hasFeature(user, 'displays.add') && (
              <Button
                variant="primary"
                className="font-semibold"
                disabled={!isHydrated}
                onClick={() => openModal('add')}
                leftIcon={Plus}
              >
                {t('Add Display')}
              </Button>
            )}
          </div>
        </div>

        <div className="flex flex-col lg:flex-row justify-between items-center gap-4">
          <div className="w-full lg:flex-1 md:min-w-0">
            {canViewFolders && (
              <FolderBreadcrumb
                currentFolderId={selectedFolderId}
                onNavigate={handleFolderChange}
                isSidebarOpen={isFolderTreeVisible}
                onToggleSidebar={() => setFolderTreeVisible(!isFolderTreeVisible)}
                onAction={folderActions.openAction}
                refreshTrigger={folderRefreshTrigger}
              />
            )}
          </div>

          <div className="flex items-center gap-2 w-full xl:w-115 lg:w-75 shrink-0">
            <div className="relative flex-1 flex">
              <div className="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                <Search className="w-4 h-4 text-gray-400" />
              </div>
              <input
                name="search"
                aria-label={t('Search displays')}
                value={globalFilter}
                disabled={!isHydrated}
                onChange={(e) => {
                  setGlobalFilter(e.target.value);
                  setPagination((prev) => ({ ...prev, pageIndex: 0 }));
                }}
                placeholder={t('Search displays...')}
                className="py-2 px-3 pl-10 block h-11.25 bg-gray-100 rounded-lg w-full border-gray-200 disabled:opacity-50 disabled:pointer-events-none disabled:bg-gray-200"
              />
            </div>
            <FilterButton
              isOpen={openFilter}
              onToggle={() => setOpenFilter((prev) => !prev)}
              activeCount={activeFilterCount}
              disabled={!isHydrated}
            />
          </div>
        </div>

        <FilterInputs
          onChange={(name, value) => {
            setFilterInputs((prev) => {
              return {
                ...prev,
                [name]: value === undefined || value === '' ? null : value,
              } as DisplayFilterInput;
            });
            setPagination((prev) => {
              return { ...prev, pageIndex: 0 };
            });
          }}
          isOpen={openFilter}
          values={filterInputs}
          options={filterOptions}
          onReset={handleResetFilters}
        />

        <QueryStatusBanner error={error} isPaused={isPaused} />

        <div className={`min-h-0 flex flex-col ${viewMode === 'map' && 'flex-1'}`}>
          {!isHydrated ? (
            <div className="flex-1 min-h-64 flex items-center justify-center bg-gray-50 animate-pulse rounded-lg border border-gray-200">
              <span className="text-gray-400 font-medium">{t('Loading your displays...')}</span>
            </div>
          ) : viewMode === 'map' ? (
            <DataMap
              onRefresh={handleRefresh}
              viewMode="map"
              onViewModeChange={setViewMode}
              availableViewModes={['table', 'map']}
            >
              <DisplayMap
                filters={filterInputs}
                folderId={canViewFolders ? selectedFolderId : null}
              />
            </DataMap>
          ) : (
            <DataTable
              columns={columns}
              data={displayList}
              pageCount={pageCount}
              rowCount={queryData?.totalCount || 0}
              pagination={pagination}
              onPaginationChange={setPagination}
              sorting={sorting}
              onSortingChange={setSorting}
              globalFilter={globalFilter}
              onGlobalFilterChange={setGlobalFilter}
              loading={isFetching}
              rowSelection={rowSelection}
              onRowSelectionChange={handleRowSelectionChange}
              onRefresh={handleRefresh}
              columnPinning={{ left: ['tableSelection'], right: ['tableActions'] }}
              columnVisibility={columnVisibility}
              onColumnVisibilityChange={setColumnVisibility}
              bulkActions={bulkActions}
              viewMode={viewMode}
              onViewModeChange={setViewMode}
              availableViewModes={['table', 'map']}
              getRowId={getRowId}
              tableLabel={t('Displays')}
            />
          )}
        </div>
      </div>

      <DisplayScreenshotPreviewer
        display={previewDisplay}
        onClose={() => setPreviewDisplay(null)}
        onRequestScreenshot={(display) => {
          setPreviewDisplay(null);
          openActionModal(display, 'requestScreenShot');
        }}
      />

      <DisplayModals
        canAdd={canAdd}
        actions={{
          activeModal,
          openModal,
          closeModal,
          handleRefresh,
          deleteError,
          isDeleting,
          isMoving,
          isActionPending,
          actionError,
        }}
        selection={{
          selectedDisplay,
          itemsToDelete,
          itemsToMove,
          actionDisplay,
          bulkActionItems,
          shareEntityIds,
          setShareEntityIds,
        }}
        handlers={{
          confirmDelete,
          handleConfirmMove: (folderId) => handleConfirmMove(itemsToMove, folderId),
          confirmAuthorise,
          confirmCheckLicence,
          confirmRequestScreenShot,
          confirmCollectNow,
          confirmWakeOnLan,
          confirmPurgeAll,
          confirmTriggerWebhook,
          confirmSetDefaultLayout,
          confirmMoveCms,
          confirmMoveCmsCancel,
          confirmSetBandwidth,
          confirmBulkAuthorise,
          confirmBulkCheckLicence,
          confirmBulkRequestScreenShot,
          confirmBulkCollectNow,
          confirmBulkTriggerWebhook,
          confirmBulkSetDefaultLayout,
          confirmSendCommand,
          confirmBulkMoveCms,
          addDisplayPrefill,
          clearAddDisplayPrefill: () => setAddDisplayPrefill(null),
          manageNewDisplay,
        }}
      />
      {canViewFolders && <FolderActionModals folderActions={folderActions} />}
    </section>
  );
}
