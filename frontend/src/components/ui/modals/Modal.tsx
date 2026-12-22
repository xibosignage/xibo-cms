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
import { CircleX, type LucideIcon, X } from 'lucide-react';
import { type RefObject, useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { twMerge } from 'tailwind-merge';

import type { ButtonProps } from '../Button';
import Button from '../Button';
import Checkbox from '../forms/Checkbox';

import { useKeydown } from '@/hooks/useKeydown';
import { autoSubmitPrefQueryKey, saveAutoSubmitPreference } from '@/services/userApi';

export interface ModalAction {
  label: string;
  onClick?: () => void;
  variant?: ButtonProps['variant'];
  isSubmit?: boolean;
  formId?: string;
  disabled?: boolean;
  className?: string;
  leftIcon?: LucideIcon;
  rightIcon?: LucideIcon;
}

const FOCUSABLE = [
  'a[href]',
  'button:not([disabled])',
  'input:not([disabled]):not([type="hidden"])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  '[tabindex]:not([tabindex="-1"])',
].join(', ');

interface OpenModal {
  container: HTMLElement;
  /** Where focus goes when it closes. */
  returnTo: HTMLElement | null;
}

/** The open modals, oldest first. Only the last is active. */
const openModals: OpenModal[] = [];

/** What the modals made inert, so closing them doesn't wake what was inert already. */
const madeInert = new Set<HTMLElement>();

/**
 * Makes the page and every open modal but the top one inert, and wakes the rest. Run on every open and close, so
 * modals that close out of order, or open in the same render, still leave only the top one active.
 */
function updateInert() {
  const top = openModals[openModals.length - 1];
  const root = document.getElementById('root');
  const behind = top ? [root, ...openModals.slice(0, -1).map((modal) => modal.container)] : [];

  madeInert.forEach((el) => {
    if (!behind.includes(el)) {
      el.removeAttribute('inert');
      madeInert.delete(el);
    }
  });
  behind.forEach((el) => {
    if (el && !el.hasAttribute('inert')) {
      el.setAttribute('inert', '');
      madeInert.add(el);
    }
  });
}

/**
 * Focuses the first control that takes focus, or the dialog. A match can still refuse it, e.g. an input hidden
 * with CSS, so each is tried in turn.
 */
function focusFirst(dialog: HTMLElement) {
  const candidates = Array.from(dialog.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(
    (el) => !el.closest('[hidden], [aria-hidden="true"]'),
  );
  for (const el of candidates) {
    el.focus({ preventScroll: true });
    if (document.activeElement === el) {
      return;
    }
  }
  dialog.focus({ preventScroll: true });
}

/**
 * While the modal is open, makes the page and any other open modal inert, so Tab and screen readers stay in the
 * top dialog, and moves focus into the dialog. On close, both are put back. Only what sits behind the modal is
 * made inert: popups that inputs portal to the body (select lists, date pickers) stay usable from the dialog,
 * which a native showModal() or a focus trap would block.
 */
function useModalFocus(
  isOpen: boolean,
  opener: HTMLElement | null,
  containerRef: RefObject<HTMLDivElement | null>,
  dialogRef: RefObject<HTMLDialogElement | null>,
) {
  useEffect(() => {
    const container = containerRef.current;
    const dialog = dialogRef.current;
    if (!isOpen || !container || !dialog) {
      return;
    }

    // The opener is gone when a modal closed and opened this one in the same click: focus is then back on what
    // opened that modal, so return there instead.
    const active = getActiveElement();
    const modal: OpenModal = {
      container,
      returnTo: opener?.isConnected ? opener : active && !dialog.contains(active) ? active : null,
    };

    openModals.push(modal);
    updateInert();

    // A field with autoFocus keeps its focus.
    if (!dialog.contains(document.activeElement)) {
      focusFirst(dialog);
    }

    return () => {
      // Closed under another modal (e.g. Session expired): focus stays in the one on top.
      const wasTop = openModals[openModals.length - 1] === modal;
      openModals.splice(openModals.indexOf(modal), 1);
      // A modal opened from this one can't return focus here any more, so it returns where this one would. Escape
      // closes stacked modals together, and the one below can clean up first.
      openModals.forEach((other) => {
        if (other.returnTo && container.contains(other.returnTo)) {
          other.returnTo = modal.returnTo;
        }
      });
      updateInert();
      if (wasTop && modal.returnTo?.isConnected) {
        modal.returnTo.focus({ preventScroll: true });
      }
    };
  }, [isOpen, opener, containerRef, dialogRef]);
}

const getActiveElement = () =>
  document.activeElement instanceof HTMLElement ? document.activeElement : null;

/**
 * The element that had focus when the modal opened, to return it there on close. Read while rendering the open, not
 * in an effect: an autoFocus field in the dialog takes focus during the commit, before any effect runs.
 */
function useOpener(isOpen: boolean) {
  const [opener, setOpener] = useState(() => (isOpen ? getActiveElement() : null));
  const [wasOpen, setWasOpen] = useState(isOpen);

  if (isOpen !== wasOpen) {
    setWasOpen(isOpen);
    if (isOpen) {
      setOpener(getActiveElement());
    }
  }

  return opener;
}

interface ModalProps {
  isOpen?: boolean;
  onClose: () => void;
  title?: string;
  ariaLabel?: string;
  children: React.ReactNode;
  actions?: ModalAction[];
  size?: 'sm' | 'md' | 'lg' | 'xl';
  closeOnOverlay?: boolean;
  className?: string;
  contentClassName?: string;
  scrollable?: boolean;
  isPending?: boolean;
  error?: React.ReactNode;
  variant?: 'standard' | 'tabbed' | 'confirmation';
  showCloseButton?: boolean;
  autoSubmitFormId?: string;
}

export default function Modal({
  isOpen = true,
  onClose,
  title,
  ariaLabel,
  children,
  actions,
  size = 'md',
  className,
  contentClassName,
  closeOnOverlay,
  scrollable = true,
  isPending = false,
  error,
  variant = 'standard',
  showCloseButton = false,
  autoSubmitFormId,
}: ModalProps) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const [autoSubmit, setAutoSubmit] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  const dialogRef = useRef<HTMLDialogElement>(null);
  const generatedId = useId();
  useKeydown('Escape', onClose, isOpen);
  const opener = useOpener(isOpen);
  useModalFocus(isOpen, opener, containerRef, dialogRef);

  const titleId = title ? `modal-title-${generatedId}` : undefined;

  if (!isOpen) {
    return null;
  }

  const persistAutoSubmit = () => {
    if (!autoSubmitFormId || !autoSubmit) {
      return;
    }

    queryClient.setQueryData(autoSubmitPrefQueryKey(autoSubmitFormId), true);
    void saveAutoSubmitPreference(autoSubmitFormId, true).catch((error) => {
      console.error('Failed to save auto-submit preference:', error);
    });
  };

  const sizeClasses = {
    sm: 'max-w-lg',
    md: 'max-w-2xl',
    lg: 'max-w-4xl',
    xl: 'max-w-300',
  };

  return createPortal(
    <div
      ref={containerRef}
      data-modal
      className={twMerge(
        'fixed inset-0 z-50 flex justify-center p-4',
        variant === 'confirmation' ? 'items-center' : 'items-start pt-[5vh]',
      )}
    >
      <div
        className="absolute inset-0 bg-black/50 backdrop-blur-xs"
        onClick={closeOnOverlay ? onClose : () => {}}
      />

      <dialog
        ref={dialogRef}
        open
        aria-modal="true"
        tabIndex={-1}
        aria-label={ariaLabel}
        aria-labelledby={titleId}
        className={twMerge(
          'relative flex flex-col w-full bg-white rounded-xl overflow-hidden outline-none shadow-lg',
          variant === 'tabbed' ? 'h-[90vh]' : 'max-h-[90vh]',
          sizeClasses[size],
          className,
        )}
      >
        {/* Pending transparent overlay */}
        {isPending && (
          <div className="absolute w-full h-full flex inset-0 items-center justify-center z-50"></div>
        )}

        {/* Header */}
        {(title || showCloseButton) && (
          <div className="shrink-0 flex items-start justify-between align-middle p-8 pb-3">
            {title && (
              <h2 id={titleId} className="text-lg font-semibold truncate">
                {title}
              </h2>
            )}
            {showCloseButton && (
              <button
                type="button"
                aria-label={t('Close')}
                onClick={onClose}
                className="size-6 shrink-0 text-gray-500 cursor-pointer hover:text-gray-600 transition-colors"
              >
                <X className="w-4 h-4" aria-hidden="true" />
              </button>
            )}
          </div>
        )}

        {/* Body */}
        <div
          className={twMerge(
            'flex-1 min-h-0 w-full flex flex-col',
            scrollable ? 'overflow-y-auto' : 'overflow-hidden',
            contentClassName,
          )}
        >
          {children}
        </div>

        {/* Error */}
        {error && (
          <div
            className="bg-red-50 border border-red-200 text-sm text-red-800 rounded-lg mx-4 my-3 p-4"
            role="alert"
            aria-labelledby="hs-with-list-label"
          >
            <div className="flex">
              <div className="shrink-0">
                <CircleX size={18} />
              </div>
              <div className="ms-4">
                <h3 id="hs-with-list-label" className="text-sm font-semibold">
                  {error}
                </h3>
              </div>
            </div>
          </div>
        )}

        {/* Footer */}
        {actions && actions.length > 0 && (
          <div
            className={twMerge(
              'shrink-0 flex flex-row items-center bg-gray-50 gap-3 px-8 py-4 border-t border-gray-100',
              autoSubmitFormId ? 'justify-between' : 'justify-end',
            )}
          >
            {autoSubmitFormId && (
              <Checkbox
                id={`auto-submit-${autoSubmitFormId}`}
                title={t('Automatically submit this form?')}
                checked={autoSubmit}
                onChange={(event) => setAutoSubmit(event.target.checked)}
              />
            )}
            {/* Full width, so an action with mr-auto can push itself (and those before it) left. */}
            <div className="flex flex-1 flex-row justify-end gap-3">
              {actions.map((action, idx) => (
                <Button
                  key={idx}
                  type={action.isSubmit ? 'submit' : 'button'}
                  form={action.formId}
                  variant={action.variant}
                  disabled={action.disabled}
                  className={action.className}
                  leftIcon={action.leftIcon}
                  rightIcon={action.rightIcon}
                  onClick={() => {
                    if (action.disabled) {
                      return;
                    }

                    if (action.variant !== 'secondary') {
                      persistAutoSubmit();
                    }

                    if (action.onClick) {
                      action.onClick();
                    } else if (!action.isSubmit) {
                      onClose();
                    }
                  }}
                >
                  {action.label}
                </Button>
              ))}
            </div>
          </div>
        )}
      </dialog>
    </div>,
    document.body,
  );
}
