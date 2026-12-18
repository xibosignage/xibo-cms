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

import { ArrowLeft, Loader2, RefreshCw, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router-dom';

import {
  ACTIVE_FILTER_KEYS,
  getInitialFilterState,
  type SspActivityFilter,
} from './SspActivityConfig';
import SspActivityFilters from './components/SspActivityFilters';
import SspActivityResults from './components/SspActivityResults';
import { useSspActivityData, useSspConnectorId, useSspPartners } from './hooks/useSspActivityData';

import Button from '@/components/ui/Button';
import FilterButton from '@/components/ui/FilterButton';
import TabNav from '@/components/ui/TabNav';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useFilteredTabs } from '@/hooks/useFilteredTabs';
import { useTableState } from '@/hooks/useTableState';
import ReportSelector from '@/pages/Reporting/Reports/shared/ReportSelector';
import { countActiveFilters } from '@/utils/filters';

export default function SspActivity() {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const reportingTabs = useFilteredTabs('reporting');

  const [submittedFilter, setSubmittedFilter] = useState<SspActivityFilter | null>(null);
  const [filtersOpen, setFiltersOpen] = useState(true);

  const { timeZone } = useDateFormatter();
  const initialFilterState = getInitialFilterState(timeZone);

  const { filterInputs, setFilterInputs, isHydrated } = useTableState<Partial<SspActivityFilter>>(
    'ssp_activity_report_page',
    {
      pagination: { pageIndex: 0, pageSize: 10 },
      sorting: [],
      columnVisibility: {},
      viewMode: 'table',
      globalFilter: '',
      filterInputs: initialFilterState,
    },
  );

  const filter: SspActivityFilter = { ...initialFilterState, ...filterInputs };

  const {
    data: connectorId,
    isLoading: connectorLoading,
    isError: connectorError,
    refetch: refetchConnector,
  } = useSspConnectorId();
  const { data: partners, isLoading: partnersLoading } = useSspPartners(connectorId ?? null);

  const partnerOptions = Object.entries(partners ?? {}).map(([value, partner]) => ({
    value,
    label: partner.name,
  }));

  const { data, isFetching, isError, error, refetch } = useSspActivityData({
    connectorId: connectorId ?? null,
    filter: submittedFilter ?? initialFilterState,
    enabled: submittedFilter !== null,
  });

  const handleApply = () => {
    setSubmittedFilter({ ...filter });
    setFiltersOpen(false);
  };

  const handleRefresh = () => {
    if (submittedFilter) {
      void refetch();
    }
  };

  const handleFilterChange = (patch: Partial<SspActivityFilter>) => {
    setFilterInputs((prev) => ({ ...initialFilterState, ...prev, ...patch }));
  };

  const connectorMissing = !connectorLoading && !connectorError && connectorId == null;

  const activeFilterCount = countActiveFilters(
    filterInputs,
    initialFilterState,
    ACTIVE_FILTER_KEYS,
  );

  return (
    <section className="flex h-full w-full min-h-0 relative outline-none overflow-hidden">
      <div className="flex-1 flex flex-col min-h-0 min-w-0 px-5 pb-5">
        <div className="flex flex-row justify-between py-4 items-center gap-4">
          <TabNav activeTab="" navigation={reportingTabs} />
          <FilterButton
            isOpen={filtersOpen}
            onToggle={() => setFiltersOpen((prev) => !prev)}
            activeCount={activeFilterCount}
            disabled={!isHydrated || connectorMissing || connectorError}
          />
        </div>

        <div className="flex items-center justify-between">
          <Button
            variant="iconLink"
            leftIcon={ArrowLeft}
            onClick={() => navigate('/reporting/all-reports')}
          >
            {t('Back')}
          </Button>

          <ReportSelector
            currentReportName="ssp-activity"
            fallbackLabel={t('SSP Activity Report')}
          />
        </div>

        {!isHydrated || connectorLoading ? (
          <div className="flex-1 flex items-center justify-center mt-4">
            <Loader2 className="w-8 h-8 animate-spin text-gray-400" />
          </div>
        ) : connectorError ? (
          <div className="flex-1 flex flex-col items-center justify-center gap-3 mt-4 bg-red-50 rounded-lg border border-dashed border-red-200">
            <TriangleAlert className="w-8 h-8 text-red-400" />
            <p className="text-red-600 text-sm">
              {t('The Xibo SSP Connector status could not be loaded.')}
            </p>
            <Button variant="tertiary" onClick={() => void refetchConnector()} leftIcon={RefreshCw}>
              {t('Retry')}
            </Button>
          </div>
        ) : connectorMissing ? (
          <div className="flex-1 flex items-center justify-center mt-4 bg-gray-50 rounded-lg border border-gray-200 border-dashed">
            <p className="text-gray-400 text-sm">
              {t('The Xibo SSP Connector is not installed or enabled.')}
            </p>
          </div>
        ) : (
          <>
            {filtersOpen && (
              <SspActivityFilters
                filter={filter}
                onFilterChange={handleFilterChange}
                onApply={handleApply}
                isLoading={isFetching}
                partnerOptions={partnerOptions}
                partnersLoading={partnersLoading}
              />
            )}

            {submittedFilter !== null ? (
              <SspActivityResults
                rows={data?.rows ?? []}
                partners={partners ?? {}}
                isFetching={isFetching}
                isError={isError}
                errorMessage={error instanceof Error ? error.message : null}
                onRefresh={handleRefresh}
              />
            ) : (
              <div className="flex-1 flex items-center justify-center mt-4 bg-gray-50 rounded-lg border border-gray-200 border-dashed">
                <p className="text-gray-400 text-sm">
                  {t('Set your date range, then click Apply to generate the report.')}
                </p>
              </div>
            )}
          </>
        )}
      </div>
    </section>
  );
}
