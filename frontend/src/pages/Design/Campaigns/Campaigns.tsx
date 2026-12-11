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
import { useLocation, useNavigate } from 'react-router-dom';

import type { CampaignFilterInput, ModalType } from './CampaignConfig';
import { CAMPAIGN_INITIAL_FILTER_STATE, getBulkActions, getCampaignColumn } from './CampaignConfig';
import { CampaignModals } from './components/CampaignModals';
import { useCampaignActions } from './hooks/useCampaignActions';
import { useCampaignData } from './hooks/useCampaignData';
import { useCampaignFilterOptions } from './hooks/useCampaignFilterOptions';

import Button from '@/components/ui/Button';
import FilterButton from '@/components/ui/FilterButton';
import FilterInputs from '@/components/ui/FilterInputs';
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
import { useSelectionState } from '@/hooks/useSelectionState';
import { useTableState } from '@/hooks/useTableState';
import type { Campaign } from '@/types/campaign';
import type { Tag } from '@/types/tag';
import { countActiveFilters } from '@/utils/filters';
import { canSaveInFolder, hasFeature } from '@/utils/permissions';
import { toggleTag } from '@/utils/tags';

export default function Campaigns() {
  const { t } = useTranslation();
  const { formatDateTime } = useDateFormatter();
  const queryClient = useQueryClient();
  const { user } = useUserContext();
  const canViewFolders = usePermissions()?.canViewFolders;
  const canSchedule = hasFeature(user, 'schedule.add');
  const canAccessAdCampaign = hasFeature(user, 'ad.campaign');
  const canTag = hasFeature(user, 'tag.tagging');
  const homeFolderId = user?.homeFolderId ?? 1;

  const location = useLocation();
  const navigate = useNavigate();
  const locationLayoutId = location.state?.layoutId;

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
  } = useTableState<CampaignFilterInput>('campaign_page', {
    pagination: { pageIndex: 0, pageSize: 10 },
    sorting: [],
    columnVisibility: {
      campaign: true,
      numberLayouts: true,
      tags: true,
      totalDuration: true,
      cyclePlaybackEnabled: false,
      playCount: true,
      ref1: false,
      ref2: false,
      ref3: false,
      ref4: false,
      ref5: false,
      createdAt: false,
      modifiedAt: true,
      modifiedByName: true,
      ...(canAccessAdCampaign
        ? {
            type: true,
            startDt: false,
            endDt: false,
            targetType: false,
            target: false,
            plays: false,
            spend: false,
            impressions: false,
          }
        : {}),
    },
    viewMode: 'table',
    globalFilter: '',
    filterInputs: CAMPAIGN_INITIAL_FILTER_STATE,
    folderId: canViewFolders ? homeFolderId : null,
  });
  const { isFolderTreeVisible, isFolderTreeStatePending, setFolderTreeVisible } =
    useFolderTreeVisible('campaign_page');

  useEffect(() => {
    if (!isHydrated) return;

    if (locationLayoutId) {
      setFilterInputs((prev) => ({ ...prev, layoutId: String(locationLayoutId) }));
      setPagination((prev) => ({ ...prev, pageIndex: 0 }));
    }
  }, [locationLayoutId, isHydrated, setFilterInputs, setPagination]);

  const [folderRefreshTrigger, setFolderRefreshTrigger] = useState(0);
  const [openFilter, setOpenFilter] = useState(false);

  const [activeModal, setActiveModal] = useState<ModalType | null>(null);

  const [itemsToDelete, setItemsToDelete] = useState<Campaign[]>([]);
  const [itemsToMove, setItemsToMove] = useState<Campaign[]>([]);
  const [bulkItems, setBulkItems] = useState<Campaign[]>([]);
  const [shareEntityIds, setShareEntityIds] = useState<number | number[] | null>(null);
  const [selectedCampaign, setSelectedCampaign] = useState<Campaign | null>(null);

  const openModal = (name: ModalType) => setActiveModal(name);
  const closeModal = () => setActiveModal(null);

  // Data fetching
  const {
    data: queryData,
    isFetching,
    isError,
    isPaused,
    error: queryError,
  } = useCampaignData({
    pagination,
    sorting,
    filter: debouncedFilter,
    advancedFilters: filterInputs,
    enabled: isHydrated,
    folderId: selectedFolderId,
  });

  const effectiveFolderId = selectedFolderId ?? homeFolderId;

  // Computed values
  const campaignList = queryData?.rows ?? [];
  const pageCount = Math.ceil((queryData?.totalCount || 0) / pagination.pageSize);
  const error = isError && queryError instanceof Error ? queryError.message : '';
  const canAddToFolder =
    hasFeature(user, 'campaign.add') &&
    canSaveInFolder(user, !!canViewFolders, effectiveFolderId, homeFolderId);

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

  const existingNames = campaignList.map((m) => m.campaign);

  const {
    rowSelection,
    setRowSelection,
    onRowSelectionChange: handleRowSelectionChange,
    getRowId,
    getAllSelectedItems,
  } = useSelectionState<Campaign>({
    list: campaignList,
    getRowId: (row) => row.campaignId.toString(),
  });

  const handleRefresh = () =>
    Promise.all([
      queryClient.invalidateQueries({ queryKey: ['campaign'] }),
      queryClient.invalidateQueries({ queryKey: ['layouts', 'campaign'] }),
    ]);

  const handleFolderChange = (folder: { id: number | null; text: string | '' }) => {
    setSelectedFolderId(folder.id);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
    setRowSelection({});
  };

  const {
    isDeleting,
    deleteError,
    setDeleteError,
    isCloning,
    confirmDelete,
    handleConfirmClone,
    handleConfirmMove,
    handlePreview,
  } = useCampaignActions({
    t,
    handleRefresh,
    closeModal,
    setRowSelection,
    setItemsToMove,
  });

  const handleDelete = (id: number) => {
    const campaign = campaignList.find((m) => m.campaignId === id);
    if (!campaign) return;

    setItemsToDelete([campaign]);
    setDeleteError(null);
    openModal('delete');
  };

  const openEditModal = (campaign: Campaign) => {
    setSelectedCampaign(campaign);
    openModal('edit');
  };

  const openAdEditor = (campaign: Campaign) => {
    navigate(`/design/campaign/${campaign.campaignId}`);
  };

  const openCopyModal = (campaign: Campaign) => {
    setSelectedCampaign(campaign);
    openModal('copy');
  };

  const openShareModal = (campaignId: number) => {
    setShareEntityIds(campaignId);
    openModal('share');
  };

  const openMoveModal = (campaign: Campaign | Campaign[]) => {
    const items = Array.isArray(campaign) ? campaign : [campaign];
    setItemsToMove(items);
    openModal('move');
  };

  const openScheduleModal = (campaign: Campaign) => {
    setSelectedCampaign(campaign);
    openModal('schedule');
  };

  const openAddModal = () => {
    openModal('add');
  };

  const handleAddSuccess = (campaign: Campaign) => {
    handleRefresh();

    if (campaign.type === 'ad') {
      openAdEditor(campaign);
    } else {
      openEditModal(campaign);
    }
  };

  const handleResetFilters = () => {
    setFilterInputs(CAMPAIGN_INITIAL_FILTER_STATE);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const handleTagClick = (tag: Tag) => {
    setFilterInputs((prev) => ({ ...prev, tags: toggleTag(prev.tags, tag) }));
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const columns = getCampaignColumn({
    t,
    formatDateTime,
    canAccessAdCampaign,
    canModify: hasFeature(user, 'campaign.modify'),
    canUserShare: hasFeature(user, 'user.sharing'),
    canPreview: hasFeature(user, 'layout.view') || hasFeature(user, 'campaign.view'),
    canViewFolders: hasFeature(user, 'folder.view'),
    canTag,
    onTagClick: handleTagClick,
    selectedTagIds: (filterInputs.tags ?? []).map((tag) => tag.tagId),
    onDelete: handleDelete,
    openEditModal,
    openAdEditor,
    openCopyModal,
    openMoveModal,
    openShareModal,
    onSchedule: canSchedule ? openScheduleModal : undefined,
    onPreview: handlePreview,
  });

  const bulkActions = getBulkActions({
    t,
    onDelete: () => {
      const allItems = getAllSelectedItems();
      setItemsToDelete(allItems);
      setDeleteError(null);
      openModal('delete');
    },
    onMove: () => {
      const allItems = getAllSelectedItems();
      setItemsToMove(allItems);
      openModal('move');
    },
    onShare: () => {
      const allItems = getAllSelectedItems();
      const ids = allItems.map((i) => i.campaignId);
      setShareEntityIds(ids);
      openModal('share');
    },
    onEditTags: canTag
      ? () => {
          setBulkItems(getAllSelectedItems());
          openModal('editTagsMultiple');
        }
      : undefined,
  });

  const { filterOptions } = useCampaignFilterOptions(t, { canAccessAdCampaign, canTag });

  const libraryTabs = useFilteredTabs('design');

  const activeFilterCount = countActiveFilters(
    filterInputs,
    CAMPAIGN_INITIAL_FILTER_STATE,
    filterOptions,
  );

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
          <TabNav activeTab="Campaigns" navigation={libraryTabs} />
          <div className="flex items-center gap-2 md:mb-0">
            <Button
              variant="primary"
              className="font-semibold"
              disabled={!canAddToFolder || !isHydrated}
              onClick={openAddModal}
              leftIcon={Plus}
            >
              {t('Add Campaign')}
            </Button>
          </div>
        </div>

        <div className="flex flex-col lg:flex-row justify-end items-center gap-4">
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
                placeholder={t('Search campaign...')}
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
            setFilterInputs((prev) => ({ ...prev, [name]: value }));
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
            <div className="flex-1 min-h-64 flex items-center justify-center bg-gray-50 animate-pulse rounded-lg border border-gray-200">
              <span className="text-gray-400 font-medium">
                {t('Loading your campaign preferences...')}
              </span>
            </div>
          ) : (
            <DataTable
              columns={columns}
              data={campaignList}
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
              exportFileName={t('Campaigns')}
            />
          )}
        </div>
      </div>
      <CampaignModals
        actions={{
          activeModal,
          closeModal,
          handleRefresh,
          deleteError,
          isDeleting,
          isCloning,
        }}
        selection={{
          selectedCampaign,
          defaultFolderId: effectiveFolderId,
          itemsToDelete,
          existingNames,
          itemsToMove,
          bulkItems,
          shareEntityIds,
          setShareEntityIds,
        }}
        handlers={{
          confirmDelete,
          handleConfirmMove: (folderId) => handleConfirmMove(itemsToMove, folderId),
          handleConfirmClone,
          handleAddSuccess,
        }}
        folderActions={folderActions}
      />
    </section>
  );
}
