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
import { Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import {
  getBulkActions,
  getDisplayGroupColumns,
  INITIAL_FILTER_STATE,
  type DisplayGroupFilterInput,
  type ModalType,
} from './DisplayGroupConfig';
import { DisplayGroupModals } from './components/DisplayGroupModals';
import { useDisplayGroupActions } from './hooks/useDisplayGroupActions';
import { useDisplayGroupData } from './hooks/useDisplayGroupData';
import { useDisplayGroupFilterOptions } from './hooks/useDisplayGroupFilterOptions';

import Button from '@/components/ui/Button';
import FilterButton from '@/components/ui/FilterButton';
import FilterInputs from '@/components/ui/FilterInputs';
import FolderActionModals from '@/components/ui/FolderActionModals';
import FolderBreadcrumb from '@/components/ui/FolderBreadCrumb';
import FolderSidebar from '@/components/ui/FolderSidebar';
import QueryStatusBanner from '@/components/ui/QueryStatusBanner';
import TabNav from '@/components/ui/TabNav';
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
import type { DisplayGroup } from '@/types/displayGroup';
import type { Tag } from '@/types/tag';
import { countActiveFilters } from '@/utils/filters';
import { filterByPermission, hasFeature } from '@/utils/permissions';
import { toggleTag } from '@/utils/tags';

export default function DisplayGroupPage() {
  const { t } = useTranslation();
  const { formatDateTime } = useDateFormatter();
  const queryClient = useQueryClient();
  const { user } = useUserContext();
  const canViewFolders = usePermissions()?.canViewFolders;
  const canSchedule = hasFeature(user, 'schedule.add');
  const canModify = hasFeature(user, 'displaygroup.modify');
  const canTag = hasFeature(user, 'tag.tagging');
  const canLimitedView =
    hasFeature(user, 'displays.limitedView') || hasFeature(user, 'displaygroup.limitedView');
  const canCommandView = hasFeature(user, 'command.view');
  const scheduleWithView = Number(user?.settings?.SCHEDULE_WITH_VIEW_PERMISSION) === 1;
  const homeFolderId = user?.homeFolderId ?? 1;

  const {
    pagination,
    setPagination,
    sorting,
    setSorting,
    columnVisibility,
    setColumnVisibility,
    globalFilter,
    debouncedFilter,
    setGlobalFilter,
    filterInputs,
    setFilterInputs,
    folderId: selectedFolderId,
    setFolderId: setSelectedFolderId,
    isHydrated,
  } = useTableState<DisplayGroupFilterInput>('displayGroup_page', {
    pagination: { pageIndex: 0, pageSize: 10 },
    sorting: [],
    columnVisibility: {
      displayGroupId: true,
      displayGroup: true,
      description: true,
      isDynamic: true,
      dynamicCriteria: true,
      dynamicCriteriaTags: true,
      tags: true,
      groupsWithPermissionsList: false,
      ref1: false,
      ref2: false,
      ref3: false,
      ref4: false,
      ref5: false,
      createdDt: false,
      modifiedDt: false,
    },
    viewMode: 'table',
    globalFilter: '',
    filterInputs: INITIAL_FILTER_STATE,
    folderId: canViewFolders ? homeFolderId : null,
  });
  const { isFolderTreeVisible, isFolderTreeStatePending, setFolderTreeVisible } =
    useFolderTreeVisible('displayGroup_page');

  const [folderRefreshTrigger, setFolderRefreshTrigger] = useState(0);
  const [openFilter, setOpenFilter] = useState(false);
  const [activeModal, setActiveModal] = useState<ModalType | null>(null);
  const [itemsToDelete, setItemsToDelete] = useState<DisplayGroup[]>([]);
  const [itemsToMove, setItemsToMove] = useState<DisplayGroup[]>([]);
  const [bulkItems, setBulkItems] = useState<DisplayGroup[]>([]);
  const [selectedDisplayGroup, setSelectedDisplayGroup] = useState<DisplayGroup | null>(null);
  const [shareEntityIds, setShareEntityIds] = useState<number | number[] | null>(null);

  const openModal = (name: ModalType) => setActiveModal(name);
  const closeModal = () => setActiveModal(null);

  const {
    data: queryData,
    isFetching,
    isError,
    isPaused,
    error: queryError,
  } = useDisplayGroupData({
    pagination,
    sorting,
    filter: debouncedFilter,
    advancedFilters: filterInputs,
    folderId: selectedFolderId,
    enabled: isHydrated,
  });

  const data = queryData?.rows;
  const pageCount = Math.ceil((queryData?.totalCount || 0) / pagination.pageSize);
  const error = isError && queryError instanceof Error ? queryError.message : '';
  const displayGroupList = data ?? [];

  const {
    rowSelection,
    setRowSelection,
    onRowSelectionChange: handleRowSelectionChange,
    getRowId,
    getAllSelectedItems,
  } = useSelectionState<DisplayGroup>({
    list: displayGroupList,
    getRowId: (row) => row.displayGroupId.toString(),
  });

  const handleRefresh = () => queryClient.invalidateQueries({ queryKey: ['displayGroup'] });

  const handleFolderChange = (folder: { id: number | null; text: string | '' }) => {
    setSelectedFolderId(folder.id);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
    setRowSelection({});
  };

  const folderActions = useFolderActions({
    onSuccess: (targetFolder) => {
      setFolderRefreshTrigger((prev) => prev + 1);
      if (targetFolder) {
        handleFolderChange({ id: targetFolder.id, text: targetFolder.text });
      } else {
        handleRefresh();
      }
    },
  });

  const handleResetFilters = () => {
    setFilterInputs(INITIAL_FILTER_STATE);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const handleTagClick = (tag: Tag) => {
    setFilterInputs((prev) => ({ ...prev, tags: toggleTag(prev.tags, tag) }));
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const {
    isDeleting,
    deleteError,
    setDeleteError,
    isCopying,
    confirmCopy,
    isMoving,
    confirmDelete,
    confirmMove,
    confirmCollectNow,
    isActionPending,
    actionError,
    setActionError,
    confirmSendCommand,
    confirmTriggerWebhook,
    confirmBulkSendCommand,
    confirmBulkTriggerWebhook,
  } = useDisplayGroupActions({
    t,
    handleRefresh,
    closeModal,
    setRowSelection,
  });

  const { guard } = useAutoSubmit();

  const existingNames = displayGroupList.map((g) => g.displayGroup).filter(Boolean);

  const columns = getDisplayGroupColumns({
    t,
    canModify,
    canTag,
    onTagClick: handleTagClick,
    selectedTagIds: (filterInputs.tags ?? []).map((tag) => tag.tagId),
    canUserShare: hasFeature(user, 'user.sharing'),
    canLimitedView,
    canCommandView,
    scheduleWithView,
    onDelete: (displayGroup) => {
      setItemsToDelete([displayGroup]);
      setDeleteError(null);
      openModal('delete');
    },
    openEditModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      openModal('edit');
    },
    openCopyModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      openModal('copy');
    },
    openMembersModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      openModal('members');
    },
    openMoveModal: canViewFolders
      ? (displayGroup) => {
          setItemsToMove([displayGroup]);
          openModal('move');
        }
      : undefined,
    openScheduleModal: canSchedule
      ? (displayGroup) => {
          setSelectedDisplayGroup(displayGroup);
          openModal('schedule');
        }
      : undefined,
    openAssignFilesModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      openModal('assignFiles');
    },
    openAssignLayoutsModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      openModal('assignLayouts');
    },
    openShareModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      openModal('share');
    },
    openSendCommandModal: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      setActionError(null);
      openModal('sendCommand');
    },
    collectNow: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      setActionError(null);
      guard(
        AUTO_SUBMIT_FORMS.displayGroupCollectNow,
        () => confirmCollectNow(displayGroup.displayGroupId, { notifyOnError: true }),
        () => openModal('collectNow'),
      );
    },
    triggerWebhook: (displayGroup) => {
      setSelectedDisplayGroup(displayGroup);
      setActionError(null);
      openModal('triggerWebhook');
    },
    formatDateTime,
  });

  const { filterOptions } = useDisplayGroupFilterOptions(t, canTag);
  const libraryTabs = useFilteredTabs('displays');

  const activeFilterCount = countActiveFilters(filterInputs, INITIAL_FILTER_STATE, filterOptions);

  const selectPermitted = (
    checkFn: (item: DisplayGroup) => boolean | number | undefined,
    actionLabel: string,
  ) => filterByPermission(getAllSelectedItems(), checkFn, t, actionLabel);

  const canEdit = (item: DisplayGroup) => item.userPermissions?.edit;

  const openBulkModal = (modal: ModalType, permittedItems: DisplayGroup[]) => {
    if (permittedItems.length === 0) {
      return;
    }
    setBulkItems(permittedItems);
    setActionError(null);
    openModal(modal);
  };

  const bulkActions = getBulkActions({
    t,
    canModify,
    canCommandView,
    onDelete: () => {
      const permittedItems = selectPermitted((item) => item.userPermissions?.delete, t('delete'));
      if (permittedItems.length === 0) {
        return;
      }
      setItemsToDelete(permittedItems);
      setDeleteError(null);
      openModal('delete');
    },
    onMove: () => {
      const permittedItems = selectPermitted(canEdit, t('move'));
      if (permittedItems.length === 0) {
        return;
      }
      setItemsToMove(permittedItems);
      openModal('move');
    },
    onBulkSendCommand: () =>
      openBulkModal(
        'bulkSendCommand',
        selectPermitted((item) => item.userPermissions?.edit || canLimitedView, t('edit')),
      ),
    onBulkTriggerWebhook: () =>
      openBulkModal('bulkTriggerWebhook', selectPermitted(canEdit, t('edit'))),
    onBulkShare: hasFeature(user, 'user.sharing')
      ? () => {
          const permittedItems = selectPermitted(
            (item) => item.userPermissions?.modifyPermissions,
            t('share'),
          );
          if (permittedItems.length === 0) {
            return;
          }
          setShareEntityIds(permittedItems.map((i) => i.displayGroupId));
          openModal('share');
        }
      : undefined,
    onEditTags: canTag
      ? () => openBulkModal('editTagsMultiple', selectPermitted(canEdit, t('edit')))
      : undefined,
  });

  return (
    <section className="flex h-full w-full min-h-0 relative outline-none overflow-hidden">
      {!isFolderTreeStatePending && (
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
          <TabNav activeTab="Display Groups" navigation={libraryTabs} />
          {hasFeature(user, 'displaygroup.add') && (
            <Button
              leftIcon={Plus}
              disabled={!isHydrated}
              onClick={() => openModal('add')}
              removeTextOnMobile
            >
              {t('Add Display Group')}
            </Button>
          )}
        </div>

        <div className="flex flex-col lg:flex-row justify-between items-center gap-4">
          <div className="w-full lg:flex-1 md:min-w-0">
            <FolderBreadcrumb
              currentFolderId={selectedFolderId}
              onNavigate={handleFolderChange}
              isSidebarOpen={isFolderTreeVisible}
              onToggleSidebar={() => setFolderTreeVisible(!isFolderTreeVisible)}
              onAction={folderActions.openAction}
              refreshTrigger={folderRefreshTrigger}
            />
          </div>

          <div className="flex items-center gap-2 w-full xl:w-115 lg:w-75 shrink-0">
            <div className="relative flex-1 flex">
              <div className="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                <Search className="w-4 h-4 text-gray-400" />
              </div>
              <input
                name="search"
                value={globalFilter}
                disabled={!isHydrated}
                onChange={(e) => {
                  setGlobalFilter(e.target.value);
                  setPagination((prev) => ({ ...prev, pageIndex: 0 }));
                }}
                placeholder={t('Search display groups...')}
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
            setFilterInputs(
              (prev) =>
                ({
                  ...prev,
                  [name]: value === undefined || value === '' ? null : value,
                }) as DisplayGroupFilterInput,
            );
            setPagination((prev) => ({ ...prev, pageIndex: 0 }));
          }}
          isOpen={openFilter}
          values={filterInputs}
          options={filterOptions}
          onReset={handleResetFilters}
        />

        <QueryStatusBanner error={error} isPaused={isPaused} />

        <div className="min-h-0 flex flex-col">
          {!isHydrated ? (
            <div className="flex-1 flex items-center justify-center bg-gray-50 animate-pulse rounded-lg border border-gray-200">
              <span className="text-gray-400 font-medium">{t('Loading display groups...')}</span>
            </div>
          ) : (
            <DataTable
              columns={columns}
              data={displayGroupList}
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
              viewMode={null}
              getRowId={getRowId}
              exportFileName={t('Display Groups')}
            />
          )}
        </div>
      </div>
      <DisplayGroupModals
        actions={{
          activeModal,
          closeModal,
          handleRefresh,
          deleteError,
          isDeleting,
          isCopying,
          isMoving,
          isActionPending,
          actionError,
        }}
        selection={{
          selectedDisplayGroup,
          itemsToDelete,
          existingNames,
          itemsToMove,
          bulkItems,
          shareEntityIds,
          setShareEntityIds,
        }}
        handlers={{
          confirmDelete,
          confirmCopy,
          confirmMove: (targetFolderId) => confirmMove(itemsToMove, targetFolderId),
          confirmCollectNow: () => {
            if (selectedDisplayGroup) {
              confirmCollectNow(selectedDisplayGroup.displayGroupId);
            }
          },
          confirmSendCommand: (displayGroupId, commandId) =>
            confirmSendCommand(displayGroupId, commandId),
          confirmTriggerWebhook: (displayGroupId, triggerCode) =>
            confirmTriggerWebhook(displayGroupId, triggerCode),
          confirmBulkSendCommand: (items, commandId) => confirmBulkSendCommand(items, commandId),
          confirmBulkTriggerWebhook: (items, triggerCode) =>
            confirmBulkTriggerWebhook(items, triggerCode),
        }}
      />
      {canViewFolders && <FolderActionModals folderActions={folderActions} />}
    </section>
  );
}
