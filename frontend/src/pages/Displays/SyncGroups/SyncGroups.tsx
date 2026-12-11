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
import type { RowSelectionState } from '@tanstack/react-table';
import { Search, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

import type { ModalType } from './SyncGroupsConfig';
import {
  getSyncGroupColumns,
  getBulkActions,
  INITIAL_FILTER_STATE,
  type SyncGroupsFilterInput,
} from './SyncGroupsConfig';
import { SyncGroupModals } from './components/SyncGroupModals';
import { useSyncGroupActions } from './hooks/useSyncGroupActions';
import { useSyncGroupFilterOptions } from './hooks/useSyncGroupFilterOptions';
import { useSyncGroupData } from './hooks/useSyncGroupsData';

import Button from '@/components/ui/Button';
import FilterButton from '@/components/ui/FilterButton';
import FilterInputs from '@/components/ui/FilterInputs';
import FolderActionModals from '@/components/ui/FolderActionModals';
import FolderBreadcrumb from '@/components/ui/FolderBreadCrumb';
import FolderSidebar from '@/components/ui/FolderSidebar';
import QueryStatusBanner from '@/components/ui/QueryStatusBanner';
import TabNav from '@/components/ui/TabNav';
import { DataTable } from '@/components/ui/table/DataTable';
import { useUserContext } from '@/context/UserContext';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useFilteredTabs } from '@/hooks/useFilteredTabs';
import { useFolderActions } from '@/hooks/useFolderActions';
import { useFolderTreeVisible } from '@/hooks/useFolderTreeVisible';
import { usePermissions } from '@/hooks/usePermissions';
import { useTableState } from '@/hooks/useTableState';
import type { SyncGroup } from '@/types/syncGroup';
import { countActiveFilters } from '@/utils/filters';
import { filterByPermission, hasFeature } from '@/utils/permissions';

export default function SyncGroups() {
  const { t } = useTranslation();
  const { formatDateTime } = useDateFormatter();
  const { user } = useUserContext();
  const queryClient = useQueryClient();
  const canViewFolders = usePermissions()?.canViewFolders;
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
  } = useTableState<SyncGroupsFilterInput>('syncgroup_page', {
    pagination: { pageIndex: 0, pageSize: 10 },
    sorting: [],
    columnVisibility: {
      syncGroupId: true,
      name: true,
    },
    viewMode: 'table',
    globalFilter: '',
    filterInputs: INITIAL_FILTER_STATE,
    folderId: canViewFolders ? homeFolderId : null,
  });
  const { isFolderTreeVisible, isFolderTreeStatePending, setFolderTreeVisible } =
    useFolderTreeVisible('syncgroup_page');

  const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
  const [selectionCache, setSelectionCache] = useState<Record<string, SyncGroup>>({});
  const [openFilter, setOpenFilter] = useState(false);
  const [folderRefreshTrigger, setFolderRefreshTrigger] = useState(0);

  const [activeModal, setActiveModal] = useState<ModalType | null>(null);
  const [itemsToDelete, setItemsToDelete] = useState<SyncGroup[]>([]);
  const [selectedSyncGroupId, setSelectedSyncGroupId] = useState<number | null>(null);
  const [shareEntityIds, setShareEntityIds] = useState<number | number[] | null>(null);

  const openModal = (name: ModalType) => setActiveModal(name);
  const closeModal = () => {
    setActiveModal(null);
    setShareEntityIds(null);
  };

  const handleRefresh = () => {
    queryClient.invalidateQueries({ queryKey: ['syncGroups'] });
  };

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
  } = useSyncGroupData({
    pagination,
    sorting,
    filter: debouncedFilter,
    folderId: canViewFolders ? selectedFolderId : null,
    advancedFilters: filterInputs,
    enabled: isHydrated,
  });

  const data = queryData?.rows;
  const pageCount = Math.ceil((queryData?.totalCount || 0) / pagination.pageSize);
  const error = isError && queryError instanceof Error ? queryError.message : '';

  const [syncGroupList, setSyncGroupList] = useState<SyncGroup[]>([]);

  useEffect(() => {
    setSyncGroupList(data ?? []);
  }, [data]);

  useEffect(() => {
    if (!syncGroupList || syncGroupList.length === 0) {
      return;
    }

    setSelectionCache((prev) => {
      const next = { ...prev };
      let hasChanges = false;

      syncGroupList.forEach((item) => {
        const id = item.syncGroupId.toString();
        if (rowSelection[id] && next[id] !== item) {
          next[id] = item;
          hasChanges = true;
        }
      });

      return hasChanges ? next : prev;
    });
  }, [syncGroupList, rowSelection]);

  const getRowId = (row: SyncGroup) => {
    return row.syncGroupId.toString();
  };

  const { isDeleting, deleteError, setDeleteError, confirmDelete } = useSyncGroupActions({
    t,
    handleRefresh,
    closeModal,
    setRowSelection,
  });

  const handleDelete = (id: number) => {
    const syncGroup = syncGroupList.find((m) => m.syncGroupId === id);
    if (!syncGroup) {
      return;
    }

    setItemsToDelete([syncGroup]);
    setDeleteError(null);
    openModal('delete');
  };

  const openAddModal = () => {
    setSelectedSyncGroupId(null);
    openModal('add');
  };

  const openEditModal = (syncGroup: SyncGroup) => {
    setSelectedSyncGroupId(syncGroup.syncGroupId);
    openModal('edit');
  };

  const openMembersModal = (syncGroup: SyncGroup) => {
    setSelectedSyncGroupId(syncGroup.syncGroupId);
    openModal('members');
  };

  const openShareModal = (syncGroup: SyncGroup) => {
    setShareEntityIds(syncGroup.syncGroupId);
    openModal('share');
  };

  const { filterOptions } = useSyncGroupFilterOptions(t);

  const handleResetFilters = () => {
    setFilterInputs(INITIAL_FILTER_STATE);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const canModify = hasFeature(user, 'display.syncModify');
  const canUserShare = hasFeature(user, 'user.sharing');

  const columns = getSyncGroupColumns({
    t,
    canModify,
    canUserShare,
    onDelete: handleDelete,
    openEditModal,
    openMembersModal,
    openShareModal,
    formatDateTime,
  });

  const getAllSelectedItems = (): SyncGroup[] => {
    return Object.keys(rowSelection)
      .map((id) => selectionCache[id])
      .filter((item): item is SyncGroup => !!item);
  };

  const bulkActions = getBulkActions({
    t,
    canShare: canModify && canUserShare,
    onDelete: () => {
      const allItems = getAllSelectedItems();
      setItemsToDelete(allItems);
      setDeleteError(null);
      openModal('delete');
    },
    onShare: () => {
      const allItems = filterByPermission(
        getAllSelectedItems(),
        (item) => item.userPermissions?.modifyPermissions,
        t,
        t('share'),
      );
      if (allItems.length === 0) {
        return;
      }
      setShareEntityIds(allItems.map((item) => item.syncGroupId));
      openModal('share');
    },
  });

  const selectedSyncGroup =
    syncGroupList.find((m) => m.syncGroupId === selectedSyncGroupId) ?? null;

  const libraryTabs = useFilteredTabs('displays');

  const activeFilterCount = countActiveFilters(filterInputs, INITIAL_FILTER_STATE, filterOptions);

  return (
    <>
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
            <TabNav activeTab="Sync Groups" navigation={libraryTabs} />
            <div className="flex items-center gap-2 md:mb-0">
              {hasFeature(user, 'display.syncAdd') && (
                <Button
                  variant="primary"
                  className="font-semibold"
                  disabled={!isHydrated}
                  onClick={openAddModal}
                  leftIcon={Plus}
                >
                  {t('Add Sync Group')}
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
                  value={globalFilter}
                  disabled={!isHydrated}
                  onChange={(e) => {
                    setGlobalFilter(e.target.value);
                    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
                  }}
                  placeholder={t('Search sync groups...')}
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
                } as SyncGroupsFilterInput;
              });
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
                <span className="text-gray-400 font-medium">{t('Loading sync groups...')}</span>
              </div>
            ) : (
              <DataTable
                columns={columns}
                data={syncGroupList}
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
                onRowSelectionChange={setRowSelection}
                onRefresh={handleRefresh}
                columnPinning={{ left: ['tableSelection'], right: ['tableActions'] }}
                columnVisibility={columnVisibility}
                onColumnVisibilityChange={setColumnVisibility}
                bulkActions={bulkActions}
                viewMode="table"
                getRowId={getRowId}
                tableLabel={t('Sync Groups')}
              />
            )}
          </div>
        </div>
      </section>

      <SyncGroupModals
        actions={{
          activeModal,
          closeModal,
          handleRefresh,
          setSyncGroupList,
          openMembersForSyncGroup: (syncGroup: SyncGroup) => {
            setSelectedSyncGroupId(syncGroup.syncGroupId);
            openModal('members');
          },
          openEditForSyncGroup: (syncGroup: SyncGroup) => {
            setSelectedSyncGroupId(syncGroup.syncGroupId);
            openModal('edit');
          },
          deleteError,
          isDeleting,
        }}
        selection={{
          selectedSyncGroup,
          itemsToDelete,
          shareEntityIds,
        }}
        handlers={{
          confirmDelete,
        }}
      />
      {canViewFolders && <FolderActionModals folderActions={folderActions} />}
    </>
  );
}
