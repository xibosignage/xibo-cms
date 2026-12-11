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

import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { RowSelectionState } from '@tanstack/react-table';
import { Search, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router-dom';

import type { ModalType } from './DatasetConfig';
import {
  getDatasetColumns,
  getBulkActions,
  INITIAL_FILTER_STATE,
  type DatasetFilterInput,
} from './DatasetConfig';
import { DatasetModals } from './components/DatasetModals';
import { useDatasetActions } from './hooks/useDatasetActions';
import { useDatasetData } from './hooks/useDatasetData';
import { useDatasetFilterOptions } from './hooks/useDatasetFilterOptions';

import Button from '@/components/ui/Button';
import FilterButton from '@/components/ui/FilterButton';
import FilterInputs from '@/components/ui/FilterInputs';
import FolderBreadcrumb from '@/components/ui/FolderBreadCrumb';
import FolderSidebar from '@/components/ui/FolderSidebar';
import { notify } from '@/components/ui/Notification';
import QueryStatusBanner from '@/components/ui/QueryStatusBanner';
import TabNav from '@/components/ui/TabNav';
import { DataTable } from '@/components/ui/table/DataTable';
import { AUTO_SUBMIT_FORMS } from '@/constants/autoSubmitForms';
import { useUserContext } from '@/context/UserContext';
import { useAutoSubmit } from '@/hooks/useAutoSubmit';
import { useFilteredTabs } from '@/hooks/useFilteredTabs';
import { useFolderActions } from '@/hooks/useFolderActions';
import { useFolderTreeVisible } from '@/hooks/useFolderTreeVisible';
import { usePermissions } from '@/hooks/usePermissions';
import { useTableState } from '@/hooks/useTableState';
import { exportDatasetCsv } from '@/services/datasetApi';
import type { Dataset } from '@/types/dataset';
import { countActiveFilters } from '@/utils/filters';
import { canSaveInFolder, filterByPermission, hasFeature } from '@/utils/permissions';

export default function Dataset() {
  const { t } = useTranslation();
  const navigate = useNavigate();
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
  } = useTableState<DatasetFilterInput>('dataset_page', {
    pagination: { pageIndex: 0, pageSize: 10 },
    sorting: [],
    columnVisibility: {
      dataSet: true,
      description: true,
      code: true,
      isRemote: true,
      isRealTime: true,
      owner: true,
      groupsWithPermissionsList: false,
      dataLastModified: false,
      lastSync: false,
    },
    viewMode: 'table',
    globalFilter: '',
    filterInputs: INITIAL_FILTER_STATE,
    folderId: canViewFolders ? homeFolderId : null,
  });
  const { isFolderTreeVisible, isFolderTreeStatePending, setFolderTreeVisible } =
    useFolderTreeVisible('dataset_page');

  const [folderRefreshTrigger, setFolderRefreshTrigger] = useState(0);
  const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
  const [selectionCache, setSelectionCache] = useState<Record<string, Dataset>>({});
  const [openFilter, setOpenFilter] = useState(false);

  const [activeModal, setActiveModal] = useState<ModalType | null>(null);

  const [itemsToDelete, setItemsToDelete] = useState<Dataset[]>([]);
  const [itemsToMove, setItemsToMove] = useState<Dataset[]>([]);
  const [shareEntityIds, setShareEntityIds] = useState<number | number[] | null>(null);
  const [selectedDatasetId, setSelectedDatasetId] = useState<number | null>(null);

  const openModal = (name: ModalType) => setActiveModal(name);
  const closeModal = () => setActiveModal(null);

  const {
    data: queryData,
    isFetching,
    isError,
    isPaused,
    error: queryError,
  } = useDatasetData({
    pagination,
    sorting,
    filter: debouncedFilter,
    advancedFilters: filterInputs,
    folderId: selectedFolderId,
    enabled: isHydrated,
  });

  const effectiveFolderId = selectedFolderId ?? homeFolderId;

  const exportCsvMutation = useMutation({
    mutationFn: (datasetId: number) => exportDatasetCsv(datasetId),
    onSuccess: () => {
      notify.success(t('CSV exported successfully'));
    },
    onError: (err) => {
      console.error('Failed to export dataset:', err);
      notify.error(t('Failed to export CSV'), {
        description: t('Please check the server logs or try again.'),
      });
    },
  });

  const data = queryData?.rows;
  const pageCount = Math.ceil((queryData?.totalCount || 0) / pagination.pageSize);
  const error = isError && queryError instanceof Error ? queryError.message : '';
  const datasetList = data ?? [];
  const canAddDataset = hasFeature(user, 'dataset.add');
  const canModify = hasFeature(user, 'dataset.modify');
  const canRealTime = hasFeature(user, 'dataset.realtime');
  const canViewData = hasFeature(user, 'dataset.data');
  const canAddToFolder =
    canAddDataset && canSaveInFolder(user, !!canViewFolders, effectiveFolderId, homeFolderId);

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

  const getRowId = (row: Dataset) => {
    return row.dataSetId.toString();
  };

  const handleRowSelectionChange = (
    updaterOrValue: RowSelectionState | ((old: RowSelectionState) => RowSelectionState),
  ) => {
    const newSelection =
      typeof updaterOrValue === 'function' ? updaterOrValue(rowSelection) : updaterOrValue;

    setRowSelection(newSelection);

    setSelectionCache((prev) => {
      const next = { ...prev };
      datasetList.forEach((item) => {
        const id = getRowId(item);
        if (newSelection[id]) {
          next[id] = item;
        }
      });
      return next;
    });
  };

  const selectedDataset = datasetList.find((m) => m.dataSetId === selectedDatasetId) ?? null;
  const existingNames = datasetList.map((m) => m.dataSet);

  const handleRefresh = () => {
    queryClient.invalidateQueries({ queryKey: ['dataset'] });
  };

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
    isClearingCache,
    confirmDelete,
    confirmClearCache,
    handleConfirmClone,
    handleConfirmMove,
  } = useDatasetActions({
    t,
    handleRefresh,
    closeModal,
    setRowSelection,
    setItemsToMove,
  });

  const { guard } = useAutoSubmit();

  const handleDelete = (id: number) => {
    const dataset = datasetList.find((m) => m.dataSetId === id);
    if (!dataset) {
      return;
    }

    setItemsToDelete([dataset]);
    setDeleteError(null);
    openModal('delete');
  };

  const openAddEditModal = (dataset: Dataset | null) => {
    if (dataset) {
      setSelectedDatasetId(dataset.dataSetId);
      openModal('edit');
    } else {
      setSelectedDatasetId(null);
      openModal('edit');
    }
  };

  const handleResetFilters = () => {
    setFilterInputs(INITIAL_FILTER_STATE);
    setPagination((prev) => ({ ...prev, pageIndex: 0 }));
  };

  const openCopyModal = (datasetId: number) => {
    setSelectedDatasetId(datasetId);
    openModal('copy');
  };

  const columns = getDatasetColumns({
    t,
    canModify,
    canViewData,
    canRealTime,
    canUserShare: hasFeature(user, 'user.sharing'),
    onDelete: handleDelete,
    openAddEditModal,
    openMoveModal: canViewFolders
      ? (dataset) => {
          setItemsToMove([dataset] as Dataset[]);
          openModal('move');
        }
      : undefined,
    openShareModal: (datasetId) => {
      setShareEntityIds(datasetId);
      openModal('share');
    },
    copyDataset: openCopyModal,
    onNavigate: (path) => {
      navigate(path);
    },
    onExportCsv: (datasetId) => exportCsvMutation.mutate(datasetId),
    onImportCsv: (datasetId) => {
      setSelectedDatasetId(datasetId);
      openModal('import');
    },
    onClearCache: (dataset) => {
      setSelectedDatasetId(dataset.dataSetId);
      guard(
        AUTO_SUBMIT_FORMS.dataSetClearCache,
        () => confirmClearCache(dataset),
        () => openModal('clearCache'),
      );
    },
  });

  const getAllSelectedItems = (): Dataset[] => {
    return Object.keys(rowSelection)
      .map((id) => selectionCache[id])
      .filter((item): item is Dataset => !!item);
  };

  const bulkActions = getBulkActions({
    t,
    canModify,
    onDelete: () => {
      const allItems = filterByPermission(
        getAllSelectedItems(),
        (d) => d.userPermissions?.delete,
        t,
        t('delete'),
      );
      if (allItems.length === 0) {
        return;
      }
      setItemsToDelete(allItems);
      setDeleteError(null);
      openModal('delete');
    },
    onMove: canViewFolders
      ? () => {
          const allItems = filterByPermission(
            getAllSelectedItems(),
            (d) => d.userPermissions?.edit,
            t,
            t('move'),
          );
          if (allItems.length === 0) {
            return;
          }
          setItemsToMove(allItems);
          openModal('move');
        }
      : undefined,
    onShare: () => {
      const allItems = filterByPermission(
        getAllSelectedItems(),
        (d) => d.userPermissions?.modifyPermissions,
        t,
        t('share'),
      );
      if (allItems.length === 0) {
        return;
      }
      const ids = allItems.map((i) => i.dataSetId);
      setShareEntityIds(ids);
      openModal('share');
    },
  });

  const { filterOptions } = useDatasetFilterOptions(t);

  const libraryTabs = useFilteredTabs('library');

  const activeFilterCount = countActiveFilters(filterInputs, INITIAL_FILTER_STATE, filterOptions);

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
          <TabNav activeTab="Datasets" navigation={libraryTabs} />
          <div className="flex items-center gap-2 md:mb-0">
            {exportCsvMutation.isPending && (
              <span className="text-sm font-medium text-xibo-blue-600 animate-pulse pr-2">
                {t('Generating CSV...')}
              </span>
            )}
            {canAddDataset && (
              <Button
                variant="primary"
                className="font-semibold"
                disabled={!canAddToFolder || !isHydrated}
                onClick={() => openAddEditModal(null)}
                leftIcon={Plus}
              >
                {t('Add Dataset')}
              </Button>
            )}
          </div>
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
                placeholder={t('Search dataset...')}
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
                {t('Loading your dataset preferences...')}
              </span>
            </div>
          ) : (
            <DataTable
              columns={columns}
              data={datasetList}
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
              exportFileName={t('Datasets')}
            />
          )}
        </div>
      </div>

      <DatasetModals
        actions={{
          activeModal,
          closeModal,
          handleRefresh,
          deleteError,
          isDeleting,
          isCloning,
          isClearingCache,
        }}
        selection={{
          selectedDataset,
          selectedDatasetId,
          defaultFolderId: effectiveFolderId,
          itemsToDelete,
          itemsToMove,
          existingNames,
          shareEntityIds,
          setShareEntityIds,
        }}
        handlers={{
          confirmDelete: (opts) => confirmDelete(itemsToDelete, opts),
          handleConfirmClone: (dataSet, description, code, copyRows) =>
            handleConfirmClone(selectedDataset, dataSet, description, code, copyRows),
          handleConfirmMove: (folderId) => {
            handleConfirmMove(itemsToMove, folderId);
          },
          confirmClearCache: () => confirmClearCache(selectedDataset),
        }}
        folderActions={folderActions}
        canUseRealTime={canRealTime}
      />
    </section>
  );
}
