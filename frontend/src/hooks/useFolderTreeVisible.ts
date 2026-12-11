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

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { notify } from '@/components/ui/Notification';
import { useUserContext } from '@/context/UserContext';
import { fetchUserPreference, saveUserPreference } from '@/services/userApi';
import { isPreferenceEnabled } from '@/utils/preferences';

const FOLDER_TREE_VISIBLE_GLOBAL_KEY = 'folderTreeVisible';

/** Whether the folder tree is shown, saved for every page or per page as the user prefers. */
export function useFolderTreeVisible(pageKey: string) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const { user } = useUserContext();
  const rememberGlobally = isPreferenceEnabled(
    user?.settings?.rememberFolderTreeStateGlobally,
    true,
  );
  const key = rememberGlobally ? FOLDER_TREE_VISIBLE_GLOBAL_KEY : `${pageKey}_folderTreeVisible`;

  const { data, isPending } = useQuery({
    queryKey: ['userPref', key],
    queryFn: () => fetchUserPreference<boolean>(key).then((v) => v ?? null),
    staleTime: Infinity,
  });

  const { mutate } = useMutation({
    mutationFn: saveUserPreference,
    onError: () => notify.error(t('Failed to save the folder tree state')),
  });

  const setFolderTreeVisible = (value: boolean) => {
    // Cancel an in-flight fetch so it cannot overwrite the user's choice.
    queryClient.cancelQueries({ queryKey: ['userPref', key] });
    queryClient.setQueryData(['userPref', key], value);
    mutate({ option: key, value });
  };

  return {
    isFolderTreeVisible: data === true,
    // True until the saved state has loaded, so the tree does not slide open once it arrives.
    isFolderTreeStatePending: isPending,
    setFolderTreeVisible,
  };
}
