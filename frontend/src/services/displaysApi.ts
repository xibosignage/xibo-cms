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

import axios from 'axios';

import { withPublicPath } from '@/config/publicPath';
import http from '@/lib/api';
import type { Display } from '@/types/display';
import type { DisplayGroup } from '@/types/displayGroup';
import type { BandwidthResponse, DisplayManageData, PlayerFault } from '@/types/displayManage';
import type { Layout } from '@/types/layout';
import type { Media } from '@/types/media';

export interface FetchDisplaysRequest {
  start: number;
  length: number;
  displayId?: number;
  display?: string;
  useRegexForName?: number;
  tags?: string;
  exactTags?: number;
  logicalOperator?: 'OR' | 'AND';
  logicalOperatorName?: 'OR' | 'AND';
  mediaInventoryStatus?: number | string;
  loggedIn?: number | string;
  authorised?: number | string;
  xmrRegistered?: number | string;
  clientType?: string;
  displayGroupId?: number | string;
  displayGroupIds?: number[];
  displayProfileId?: number | string;
  orientation?: string;
  commercialLicence?: number | string;
  isPlayerSupported?: number | string;
  clientCode?: string;
  customId?: string;
  macAddress?: string;
  clientAddress?: string;
  lastAccessed?: string;
  folderId?: number | null;
  sortBy?: string;
  sortDir?: string;
  signal?: AbortSignal;
}

export interface FetchDisplaysResponse {
  rows: Display[];
  totalCount: number;
}

export async function fetchDisplays(
  options: FetchDisplaysRequest = { start: 0, length: 10 },
): Promise<FetchDisplaysResponse> {
  const { signal, ...queryParams } = options;

  const response = await http.get('/display', {
    params: queryParams,
    signal,
  });

  const rows = response.data;
  const totalCountHeader = response.headers['x-total-count'];
  const totalCount = totalCountHeader ? parseInt(totalCountHeader, 10) : 0;

  return { rows, totalCount };
}

export interface UpdateDisplayRequest {
  display: string;
  description?: string;
  licensed?: number;
  incSchedule?: number;
  emailAlert?: number;
  alertTimeout?: number;
  latitude?: number | null;
  longitude?: number | null;
  timeZone?: string;
  address?: string;
  screenSize?: number | null;
  displayTypeId?: number | null;
  venueId?: number | null;
  isMobile?: number;
  isOutdoor?: number;
  bandwidthLimit?: number | null;
  costPerPlay?: number | null;
  impressionsPerPlay?: number | null;
  ref1?: string;
  ref2?: string;
  ref3?: string;
  ref4?: string;
  ref5?: string;
  customId?: string;
  displayProfileId?: number | null;
  defaultLayoutId?: number | null;
  license?: string;
  tags?: string;
  languages?: string[];
  wakeOnLanEnabled?: number;
  broadCastAddress?: string;
  secureOn?: string;
  wakeOnLanTime?: string;
  cidr?: string;
  teamViewerSerial?: string;
  webkeySerial?: string;
  auditingUntil?: string;
  clearCachedData?: number;
  rekeyXmr?: number;
  folderId?: number | null;
  overrideValues?: Record<string, string>;
}

export async function updateDisplay(
  displayId: number | string,
  data: UpdateDisplayRequest,
): Promise<Display> {
  const params = new URLSearchParams();
  const { overrideValues, languages, ...rest } = data;

  Object.entries(rest).forEach(([key, value]) => {
    if (value !== null && value !== undefined && value !== '') {
      params.append(key, String(value));
    }
  });

  if (languages && languages.length > 0) {
    languages.forEach((lang) => params.append('languages[]', lang));
  }

  if (overrideValues) {
    Object.entries(overrideValues).forEach(([key, value]) => {
      if (key === 'pictureOptions') {
        try {
          const parsed = JSON.parse(value) as Record<string, string | number>;
          const entries = Object.entries(parsed).filter(([prop]) => prop !== '');
          if (entries.length > 0) {
            entries.forEach(([property, val], i) => {
              params.append(`pictureControls[${i}][property]`, property);
              params.append(`pictureControls[${i}][value]`, String(val));
            });
          } else {
            params.append('pictureControls[0][property]', '');
            params.append('pictureControls[0][value]', '0');
          }
        } catch {
          params.append(key, value);
        }
      } else if (key === 'timers') {
        try {
          const parsed = JSON.parse(value) as unknown;
          if (Array.isArray(parsed)) {
            // Hisense format: flat array of indexed rules
            (
              parsed as Array<{
                index: number;
                dayScope: number;
                time: string;
                manualWeeks?: number[];
              }>
            ).forEach((rule, i) => {
              params.append(`timers[${i}][index]`, String(rule.index));
              params.append(`timers[${i}][type]`, String(rule.dayScope));
              params.append(`timers[${i}][time]`, rule.time);
              if (rule.manualWeeks) {
                rule.manualWeeks.forEach((day, j) => {
                  params.append(`timers[${i}][manualWeeks][${j}]`, String(day));
                });
              }
            });
          } else {
            // LG/SSSP format: day-keyed object
            const entries = Object.entries(
              parsed as Record<string, { on?: string; off?: string }>,
            ).filter(([day]) => day !== '');
            if (entries.length > 0) {
              entries.forEach(([day, times], i) => {
                params.append(`timers[${i}][day]`, day);
                params.append(`timers[${i}][on]`, times.on ?? '');
                params.append(`timers[${i}][off]`, times.off ?? '');
              });
            } else {
              params.append('timers[0][day]', '');
              params.append('timers[0][on]', '');
              params.append('timers[0][off]', '');
            }
          }
        } catch {
          params.append(key, value);
        }
      } else if (key === 'hisensePictureOptions') {
        // Decompose grouped hisense picture JSON into individual params
        try {
          const parsed = JSON.parse(value) as Record<string, number>;
          Object.entries(parsed).forEach(([prop, val]) => {
            if (prop !== '') {
              params.append(prop, String(val));
            }
          });
        } catch (e) {
          console.warn('Failed to parse hisensePictureOptions override JSON:', e);
        }
      } else if (key === 'lockOptions') {
        try {
          const parsed = JSON.parse(value) as {
            usblock?: boolean | null;
            osdlock?: boolean | null;
            keylock?: { local?: string; remote?: string };
          };
          params.append(
            'usblock',
            parsed.usblock === true ? 'true' : parsed.usblock === false ? 'false' : 'empty',
          );
          params.append(
            'osdlock',
            parsed.osdlock === true ? 'true' : parsed.osdlock === false ? 'false' : 'empty',
          );
          if (parsed.keylock?.local) {
            params.append('keylockLocal', parsed.keylock.local);
          }
          if (parsed.keylock?.remote) {
            params.append('keylockRemote', parsed.keylock.remote);
          }
        } catch {
          params.append(key, value);
        }
      } else {
        params.append(key, value);
      }
    });
  }

  const response = await http.put(`/display/${displayId}`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });

  return response.data;
}

export async function deleteDisplay(displayId: number | string): Promise<void> {
  await http.delete(`/display/${displayId}`, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

export async function toggleDisplayAuthorised(displayId: number | string): Promise<Display> {
  const response = await http.put(`/display/authorise/${displayId}`, null, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
  return response.data;
}

/**
 * Toggles authorised for several displays in one request. The CMS counts every display being authorised against
 * the licences still free, and changes none of them when they don't all fit.
 */
export async function toggleDisplaysAuthorised(displayIds: (number | string)[]): Promise<void> {
  const params = new URLSearchParams();
  displayIds.forEach((id) => params.append('ids[]', String(id)));
  await http.put('/display/authorise', params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export interface DisplayMapFeature {
  type: 'Feature';
  geometry: { type: 'Point'; coordinates: [number, number] };
  properties: {
    displayId: number;
    display: string;
    status: string;
    mediaInventoryStatus: number;
    loggedIn: number;
    orientation: string;
    displayProfile: string;
    resolution: string | null;
    lastAccessed: number | null;
    thumbnail?: string;
  };
}

export interface DisplayMapFeatureCollection {
  type: 'FeatureCollection';
  features: DisplayMapFeature[];
}

export async function fetchDisplaysMap(
  params: Record<string, unknown> = {},
): Promise<DisplayMapFeatureCollection> {
  const response = await axios.get(withPublicPath('display/map'), {
    params,
    withCredentials: true,
  });
  return response.data;
}

export interface DisplayVenue {
  venueId: number;
  venueName: string;
}

export async function fetchDisplayVenues(): Promise<DisplayVenue[]> {
  const response = await http.get('/displayvenue');
  return response.data;
}

export async function fetchDisplayLocales(): Promise<{ id: string; value: string }[]> {
  const response = await http.get('/display/locales');
  return response.data;
}

export async function addDisplayViaCode(
  input:
    | string
    | {
        userCode: string;
        displayName?: string;
        folderId?: number | null;
        displayGroupId?: number | null;
        authorised?: boolean;
      },
): Promise<void> {
  const opts = typeof input === 'string' ? { userCode: input } : input;
  const params = new URLSearchParams({ user_code: opts.userCode });
  if (opts.displayName) params.append('displayName', opts.displayName);
  if (opts.folderId != null) params.append('folderId', String(opts.folderId));
  if (opts.displayGroupId != null) params.append('displayGroupId', String(opts.displayGroupId));
  if (opts.authorised !== undefined) params.append('authorised', opts.authorised ? '1' : '0');
  await http.post('/display/addViaCode', params.toString(), {
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
  });
}

export interface LicenceUsage {
  /** null means unlimited. */
  maxLicensed: number | null;
  currentlyLicensed: number;
  /** null means unlimited. */
  available: number | null;
}

export async function fetchLicenceUsage(): Promise<LicenceUsage> {
  const response = await http.get('/display/licence/usage');
  return response.data;
}

export interface ConnectDetails {
  /** The address a Player must be pointed at, as the CMS itself resolves it. */
  cmsAddress: string;
  cmsKey: string;
}

export async function fetchConnectDetails(): Promise<ConnectDetails> {
  const response = await http.get('/display/connect/details');
  return response.data;
}

export interface ConnectCode {
  /** Four characters, unambiguous alphabet, single use. */
  code: string;
  expiresInMinutes: number;
}

/** Issue a one-time code for a manually configured Player. It identifies the Player only. */
export async function fetchConnectCode(): Promise<ConnectCode> {
  const response = await http.post('/display/connect/code', {});
  return response.data;
}

export interface ConnectStatus {
  /** The code was never issued, or has passed its 30 minute life. */
  expired: boolean;
  connected: boolean;
  displayId: number | null;
  display: string | null;
  /** The Player was already registered, so it wasn't added again and no settings were applied. */
  existing?: boolean;
}

export async function fetchConnectStatus(code: string): Promise<ConnectStatus> {
  const response = await http.get('/display/connect/status', { params: { code } });
  return response.data;
}

export interface ConnectApplied {
  displayId: number;
  display: string;
  licensed: number;
  folderId: number;
  /** False when the display ended up in a folder this user can't see. */
  viewable: boolean;
  /** False when a display group was chosen but the display couldn't be added to it. */
  displayGroupAssigned: boolean;
}

/**
 * Apply the Add Display settings to the Player that connected with a manual-connect code.
 *
 * The CMS applies them on the user's behalf, as it does for an activation code, so this works even
 * when the Player registered in a folder the user has no rights over. Name, folder and group are
 * only honoured for users who can edit displays.
 */
export async function applyConnectSettings(
  code: string,
  opts: {
    displayName?: string;
    folderId?: number | null;
    displayGroupId?: number | null;
    authorised: boolean;
  },
): Promise<ConnectApplied> {
  const params = new URLSearchParams({ authorised: opts.authorised ? '1' : '0' });
  if (opts.displayName) params.append('displayName', opts.displayName);
  if (opts.folderId != null) params.append('folderId', String(opts.folderId));
  if (opts.displayGroupId != null) params.append('displayGroupId', String(opts.displayGroupId));
  const response = await http.put(
    `/display/connect/${encodeURIComponent(code)}`,
    params.toString(),
    { headers: { 'Content-Type': 'application/x-www-form-urlencoded' } },
  );
  return response.data;
}

export async function checkLicence(displayId: number | string): Promise<void> {
  await http.put(`/display/licenceCheck/${displayId}`, null, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

export async function requestScreenShot(displayId: number | string): Promise<void> {
  await http.put(`/display/requestscreenshot/${displayId}`, null, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

// Sent without credentials or the CSRF header, as a redirect target may allow any origin and
// the header would follow the redirect.
export async function fetchDisplayScreenshotBlob(
  displayId: number | string,
  signal?: AbortSignal,
): Promise<Blob> {
  const response = await http.get(`/display/screenshot/${displayId}`, {
    responseType: 'blob',
    withCredentials: false,
    withXSRFToken: false,
    signal,
  });
  return response.data;
}

export type DisplayStatusWindow = Record<string, string | number> | string | unknown[];

export async function fetchDisplayStatusWindow(
  displayId: number | string,
  signal?: AbortSignal,
): Promise<DisplayStatusWindow> {
  const response = await http.get(`/display/status/${displayId}`, { signal });
  return response.data;
}

export async function collectNow(displayGroupId: number | string): Promise<void> {
  await http.post(`/displaygroup/${displayGroupId}/action/collectNow`, null, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

export async function wakeOnLan(displayId: number | string): Promise<void> {
  await http.post(`/display/wol/${displayId}`, null, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

export async function purgeAll(displayId: number | string): Promise<void> {
  await http.put(`/display/purgeAll/${displayId}`, null, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

export async function triggerWebhook(
  displayGroupId: number | string,
  triggerCode: string,
): Promise<void> {
  const params = new URLSearchParams({ triggerCode });
  await http.post(`/displaygroup/${displayGroupId}/action/triggerWebhook`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function setDefaultLayout(displayId: number, layoutId: number): Promise<void> {
  const params = new URLSearchParams();
  params.append('layoutId', String(layoutId));
  await http.put(`/display/defaultlayout/${displayId}`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
    },
  });
}

export interface MoveCmsData {
  newCmsAddress: string;
  newCmsKey: string;
  twoFactorCode: string;
}

export async function moveCms(displayId: number | string, data: MoveCmsData): Promise<void> {
  const params = new URLSearchParams({
    newCmsAddress: data.newCmsAddress,
    newCmsKey: data.newCmsKey,
    twoFactorCode: data.twoFactorCode,
  });
  await http.put(`/display/${displayId}/moveCms`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function moveCmsCancel(displayId: number | string): Promise<void> {
  await http.delete(`/display/${displayId}/moveCms`, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
}

export async function setBandwidthLimitMultiple(
  ids: number[],
  bandwidthLimitKb: number,
): Promise<void> {
  const params = new URLSearchParams({
    ids: ids.join(','),
    bandwidthLimit: String(bandwidthLimitKb),
    bandwidthLimitUnits: 'kb',
  });
  await http.put('/display/setBandwidthLimit/multi', params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function sendCommand(
  displayGroupId: number | string,
  commandId: number,
): Promise<void> {
  const params = new URLSearchParams({ commandId: String(commandId) });
  await http.post(`/displaygroup/${displayGroupId}/action/command`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function fetchDisplayGroupMedia(displayGroupId: number | string): Promise<Media[]> {
  const response = await http.get(`/displaygroup/${displayGroupId}/media`, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
  return response.data;
}

export async function assignMedia(
  displayGroupId: number | string,
  mediaIds: number[],
  unassignMediaIds: number[] = [],
): Promise<void> {
  const params = new URLSearchParams();
  mediaIds.forEach((id) => params.append('mediaId[]', String(id)));
  unassignMediaIds.forEach((id) => params.append('unassignMediaId[]', String(id)));
  await http.post(`/displaygroup/${displayGroupId}/media/assign`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function fetchDisplayGroupLayouts(displayGroupId: number | string): Promise<Layout[]> {
  const response = await http.get(`/displaygroup/${displayGroupId}/layouts`, {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
  return response.data;
}

export async function assignLayouts(
  displayGroupId: number | string,
  layoutIds: number[],
  unassignLayoutIds: number[] = [],
): Promise<void> {
  const params = new URLSearchParams();
  layoutIds.forEach((id) => params.append('layoutId[]', String(id)));
  unassignLayoutIds.forEach((id) => params.append('unassignLayoutId[]', String(id)));
  await http.post(`/displaygroup/${displayGroupId}/layout/assign`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function fetchDisplayGroupMembership(
  displayGroupId: number | string,
): Promise<DisplayGroup[]> {
  const response = await http.get('/displaygroup', {
    params: { displayId: displayGroupId, isDisplaySpecific: 0 },
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
  return response.data;
}

export async function assignDisplayGroups(
  displayId: number | string,
  displayGroupIds: number[],
  unassignDisplayGroupIds: number[] = [],
): Promise<void> {
  const params = new URLSearchParams();
  displayGroupIds.forEach((id) => params.append('displayGroupId[]', String(id)));
  unassignDisplayGroupIds.forEach((id) => params.append('unassignDisplayGroupId[]', String(id)));
  await http.post(`/display/${displayId}/displaygroup/assign`, params.toString(), {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-Requested-With': 'XMLHttpRequest',
    },
  });
}

export async function fetchDisplayManageData(
  displayId: number,
  signal?: AbortSignal,
): Promise<DisplayManageData> {
  const response = await http.get(`/display/manage/${displayId}`, { signal });
  return response.data;
}

export async function fetchPlayerFaults(
  displayId: number,
  signal?: AbortSignal,
): Promise<PlayerFault[]> {
  const response = await http.get(`/display/faults/${displayId}`, { signal });
  return response.data;
}

export async function fetchBandwidthData(
  params: { displayId: number; fromDt: string; toDt: string },
  signal?: AbortSignal,
): Promise<BandwidthResponse> {
  const response = await http.get('/stats/data/bandwidth', { params, signal });
  return response.data;
}
