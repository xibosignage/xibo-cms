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

import type { RowSelectionState } from '@tanstack/react-table';
import { isAxiosError } from 'axios';
import type { TFunction } from 'i18next';
import type { Dispatch, SetStateAction } from 'react';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';

import { notify } from '@/components/ui/Notification';
import {
  checkLicence,
  collectNow,
  deleteDisplay,
  moveCms,
  moveCmsCancel,
  purgeAll,
  requestScreenShot,
  sendCommand,
  setBandwidthLimitMultiple,
  setDefaultLayout,
  toggleDisplayAuthorised,
  toggleDisplaysAuthorised,
  triggerWebhook,
  wakeOnLan,
} from '@/services/displaysApi';
import type { MoveCmsData } from '@/services/displaysApi';
import { selectFolder, type ApiResult } from '@/services/folderApi';
import type { Display, DisplayCommandTarget } from '@/types/display';
import { isAlreadyDeletedError } from '@/utils/errors';

interface UseDisplaysActionsProps {
  t: TFunction;
  handleRefresh: () => void;
  closeModal: () => void;
  setRowSelection: Dispatch<SetStateAction<RowSelectionState>>;
  showThumbnailColumn: boolean;
  revealThumbnailColumns: () => void;
}

export function useDisplaysActions({
  t,
  handleRefresh,
  closeModal,
  setRowSelection,
  showThumbnailColumn,
  revealThumbnailColumns,
}: UseDisplaysActionsProps) {
  const navigate = useNavigate();

  const [isDeleting, setIsDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const [isMoving, setIsMoving] = useState(false);
  const [isActionPending, setIsActionPending] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);

  const confirmDelete = async (itemsToDelete: Display[]) => {
    if (itemsToDelete.length === 0 || isDeleting) {
      return;
    }

    try {
      setIsDeleting(true);
      const results = await Promise.allSettled(
        itemsToDelete.map((item) => deleteDisplay(item.displayId)),
      );

      const trueFailed = results.filter(
        (r) => r.status === 'rejected' && !isAlreadyDeletedError(r.reason),
      );
      const deletedCount = itemsToDelete.length - trueFailed.length;

      if (trueFailed.length > 0) {
        const firstRejected = trueFailed[0] as PromiseRejectedResult;
        const reason = firstRejected.reason;
        const specificMessage =
          isAxiosError(reason) && reason.response?.data?.message
            ? reason.response.data.message
            : undefined;
        const failurePart =
          specificMessage ??
          t('{{count}} display(s) could not be deleted.', { count: trueFailed.length });
        const successPart =
          deletedCount > 0
            ? t('{{count}} display(s) deleted successfully.', { count: deletedCount })
            : '';

        setDeleteError([successPart, failurePart].filter(Boolean).join(' '));
        setRowSelection({});
        handleRefresh();
        return;
      }

      notify.success(t('{{count}} display(s) deleted successfully.', { count: deletedCount }));
      setRowSelection({});
      handleRefresh();
      closeModal();
    } finally {
      setIsDeleting(false);
    }
  };

  const handleConfirmMove = async (itemsToMove: Display[], newFolderId: number) => {
    if (!itemsToMove || itemsToMove.length === 0) {
      return;
    }

    setIsMoving(true);
    try {
      const results: ApiResult[] = [];
      for (const item of itemsToMove) {
        results.push(
          await selectFolder({
            folderId: newFolderId,
            targetId: item.displayGroupId,
            targetType: 'displaygroup',
          }),
        );
      }
      const failures = results.filter((res) => !res.success);

      if (failures.length === 0) {
        notify.info(t('{{count}} items moved successfully!', { count: itemsToMove.length }));
      } else if (failures.length === itemsToMove.length) {
        notify.error(t('Failed to move items.'));
      } else {
        notify.warning(
          t('Moved {{success}} items, but {{fail}} failed.', {
            success: itemsToMove.length - failures.length,
            fail: failures.length,
          }),
        );
      }

      setRowSelection({});
      handleRefresh();
      closeModal();
    } catch (error) {
      console.error(error);
      notify.error(
        isAxiosError(error) && error.response?.data?.message
          ? error.response.data.message
          : t('Failed to move one or more displays.'),
      );
    } finally {
      setIsMoving(false);
    }
  };

  const runAction = async (
    fn: () => Promise<unknown>,
    errorMessage: string,
    options?: { notifyOnError?: boolean },
  ) => {
    try {
      setIsActionPending(true);
      await fn();
      handleRefresh();
      closeModal();
    } catch (error) {
      console.error(error);
      const message =
        isAxiosError(error) && error.response?.data?.message
          ? error.response.data.message
          : errorMessage;

      // On the auto-submit path there is no dialog to host the inline error, so surface a toast.
      if (options?.notifyOnError) {
        notify.error(message);
      } else {
        setActionError(message);
      }
    } finally {
      setIsActionPending(false);
    }
  };

  const confirmAuthorise = (display: Display, options?: { notifyOnError?: boolean }) =>
    runAction(
      () => toggleDisplayAuthorised(display.displayId),
      t('Failed to toggle authorisation.'),
      options,
    );

  const confirmCheckLicence = (display: Display, options?: { notifyOnError?: boolean }) =>
    runAction(() => checkLicence(display.displayId), t('Failed to check licence.'), options);

  const confirmRequestScreenShot = (display: Display, options?: { notifyOnError?: boolean }) => {
    if (showThumbnailColumn) {
      revealThumbnailColumns();
    }

    return runAction(
      () => requestScreenShot(display.displayId),
      t('Failed to request screenshot.'),
      options,
    );
  };

  const confirmCollectNow = (display: Display, options?: { notifyOnError?: boolean }) =>
    runAction(
      () => collectNow(display.displayGroupId),
      t('Failed to trigger collection.'),
      options,
    );

  const confirmWakeOnLan = (display: Display) =>
    runAction(() => wakeOnLan(display.displayId), t('Failed to send Wake on LAN.'));

  const confirmPurgeAll = (display: Display) =>
    runAction(() => purgeAll(display.displayId), t('Failed to purge display data.'));

  const confirmTriggerWebhook = (display: Display, triggerCode: string) =>
    runAction(
      () => triggerWebhook(display.displayGroupId, triggerCode),
      t('Failed to trigger webhook.'),
    );

  const confirmSetDefaultLayout = (display: Display, layoutId: number) =>
    runAction(
      () => setDefaultLayout(display.displayId, layoutId),
      t('Failed to set default layout.'),
    );

  const runBulkAction = async (
    promises: (() => Promise<unknown>)[],
    errorMessage: string,
    successMessage?: string,
  ) => {
    try {
      setIsActionPending(true);
      const results = await Promise.allSettled(promises.map((fn) => fn()));
      const failed = results.filter((r) => r.status === 'rejected');
      if (failed.length > 0) {
        const firstRejected = failed[0] as PromiseRejectedResult;
        const reason = firstRejected.reason;
        const message =
          isAxiosError(reason) && reason.response?.data?.message
            ? reason.response.data.message
            : errorMessage;
        setActionError(message);
        handleRefresh();
      } else {
        if (successMessage) {
          notify.success(successMessage);
        }
        handleRefresh();
        closeModal();
      }
    } finally {
      setIsActionPending(false);
    }
  };

  const confirmMoveCms = (display: Display, data: MoveCmsData) =>
    runAction(() => moveCms(display.displayId, data), t('Failed to transfer to another CMS.'));

  const confirmBulkMoveCms = (items: Display[], data: MoveCmsData) =>
    runBulkAction(
      items.map((d) => () => moveCms(d.displayId, data)),
      t('Failed to transfer one or more displays to another CMS.'),
      t('{{count}} display(s) transferred successfully.', { count: items.length }),
    );

  const confirmMoveCmsCancel = (display: Display) =>
    runAction(() => moveCmsCancel(display.displayId), t('Failed to cancel CMS transfer.'));

  const confirmSetBandwidth = (items: Display[], bandwidthLimitKb: number) =>
    runAction(async () => {
      await setBandwidthLimitMultiple(
        items.map((d) => d.displayId),
        bandwidthLimitKb,
      );
      notify.success(t('{{count}} display(s) updated successfully.', { count: items.length }));
    }, t('Failed to set bandwidth limit.'));

  // One request for the whole selection, so the CMS can count every display being authorised against the
  // licences still free and refuse the batch with how many can still be authorised.
  const confirmBulkAuthorise = (items: Display[]) =>
    runAction(async () => {
      await toggleDisplaysAuthorised(items.map((d) => d.displayId));
      setRowSelection({});
      notify.success(t('{{count}} display(s) updated successfully.', { count: items.length }));
    }, t('Failed to toggle authorisation for one or more displays.'));

  const confirmBulkCheckLicence = (items: Display[]) =>
    runBulkAction(
      items.map((d) => () => checkLicence(d.displayId)),
      t('Failed to check licence for one or more displays.'),
      t('Licence check requested for {{count}} display(s).', { count: items.length }),
    );

  const confirmBulkRequestScreenShot = (items: Display[]) => {
    if (showThumbnailColumn) {
      revealThumbnailColumns();
    }

    return runBulkAction(
      items.map((d) => () => requestScreenShot(d.displayId)),
      t('Failed to request screenshot for one or more displays.'),
      t('Screenshot requested for {{count}} display(s).', { count: items.length }),
    );
  };

  const confirmBulkCollectNow = (items: Display[]) =>
    runBulkAction(
      items.map((d) => () => collectNow(d.displayGroupId)),
      t('Failed to trigger collection for one or more displays.'),
      t('Collection triggered for {{count}} display(s).', { count: items.length }),
    );

  const confirmBulkTriggerWebhook = (items: DisplayCommandTarget[], triggerCode: string) =>
    runBulkAction(
      items.map((d) => () => triggerWebhook(d.displayGroupId, triggerCode)),
      t('Failed to trigger webhook for one or more displays.'),
      t('Webhook triggered for {{count}} display(s).', { count: items.length }),
    );

  const confirmBulkSetDefaultLayout = (items: Display[], layoutId: number) =>
    runBulkAction(
      items.map((d) => () => setDefaultLayout(d.displayId, layoutId)),
      t('Failed to set default layout for one or more displays.'),
      t('Default layout set for {{count}} display(s).', { count: items.length }),
    );

  const confirmSendCommand = (items: DisplayCommandTarget[], commandId: number) =>
    runBulkAction(
      items.map((d) => () => sendCommand(d.displayGroupId, commandId)),
      t('Failed to send command to one or more displays.'),
      t('Command sent to {{count}} display(s).', { count: items.length }),
    );

  const handleJumpToScheduledLayouts = (displayGroupId: number) => {
    navigate('/design/layout', {
      state: { activeDisplayGroupId: displayGroupId },
    });
  };

  return {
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
    confirmBulkMoveCms,
    confirmSetBandwidth,
    confirmBulkAuthorise,
    confirmBulkCheckLicence,
    confirmBulkRequestScreenShot,
    confirmBulkCollectNow,
    confirmBulkTriggerWebhook,
    confirmBulkSetDefaultLayout,
    confirmSendCommand,
    handleJumpToScheduledLayouts,
  };
}
