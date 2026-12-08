import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

let viteServer;
let PriorityBadge;
let ConfirmActionModal;

before(async () => {
  viteServer = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
  });
  ({ default: PriorityBadge } = await viteServer.ssrLoadModule('/src/components/PriorityBadge.jsx'));
  ({ default: ConfirmActionModal } = await viteServer.ssrLoadModule('/src/components/ConfirmActionModal.jsx'));
});

after(async () => {
  if (viteServer) {
    await viteServer.close();
  }
});

describe('PriorityBadge', () => {
  it('renders base Low/Medium/High priorities cleanly without SLA or Override pills', () => {
    const html = renderToStaticMarkup(React.createElement(PriorityBadge, { priority: 'medium' }));
    assert.match(html, /Medium Priority/);
    assert.doesNotMatch(html, /SLA Escalated/);
    assert.doesNotMatch(html, /Overridden/);
  });

  it('distinguishes genuine Critical from CRITICAL – SLA ESCALATED', () => {
    const genuineHtml = renderToStaticMarkup(
      React.createElement(PriorityBadge, {
        priority: 'critical',
        isSlaEscalated: false,
        isCriticalSlaEscalated: false,
      })
    );
    assert.match(genuineHtml, /Critical Priority/);
    assert.doesNotMatch(genuineHtml, /CRITICAL – SLA ESCALATED/);
    assert.match(genuineHtml, /bg-red-50/);

    const slaCriticalHtml = renderToStaticMarkup(
      React.createElement(PriorityBadge, {
        priority: 'critical',
        isSlaEscalated: true,
        isCriticalSlaEscalated: true,
      })
    );
    assert.match(slaCriticalHtml, /CRITICAL – SLA ESCALATED/);
    assert.match(slaCriticalHtml, /bg-rose-100/);
    assert.doesNotMatch(slaCriticalHtml, />SLA Escalated</);
  });

  it('renders SLA Escalated pill for non-critical SLA-escalated effective priorities and Overridden pill when manually overridden', () => {
    const escalatedHtml = renderToStaticMarkup(
      React.createElement(PriorityBadge, {
        priority: 'high',
        isSlaEscalated: true,
        isCriticalSlaEscalated: false,
      })
    );
    assert.match(escalatedHtml, /High Priority/);
    assert.match(escalatedHtml, /SLA Escalated/);

    const overriddenHtml = renderToStaticMarkup(
      React.createElement(PriorityBadge, {
        priority: 'high',
        isOverridden: true,
      })
    );
    assert.match(overriddenHtml, /High Priority/);
    assert.match(overriddenHtml, /Overridden/);
  });
});

describe('ConfirmActionModal', () => {
  it('renders nothing when isOpen is false', () => {
    const html = renderToStaticMarkup(
      React.createElement(ConfirmActionModal, {
        isOpen: false,
        title: 'Mark Concern as Resolved',
        onConfirm: () => {},
        onCancel: () => {},
      })
    );
    assert.equal(html, '');
  });

  it('renders accessible dialog with SCMS primary blue styling for success variant', () => {
    const html = renderToStaticMarkup(
      React.createElement(ConfirmActionModal, {
        isOpen: true,
        variant: 'success',
        eyebrow: 'Concern Resolution',
        iconType: 'resolve',
        title: 'Mark Concern as Resolved',
        description: 'Are you sure you want to mark this concern as resolved?',
        confirmLabel: 'Mark as Resolved',
        cancelLabel: 'Cancel',
        onConfirm: () => {},
        onCancel: () => {},
      })
    );
    assert.match(html, /role="dialog"/);
    assert.match(html, /aria-modal="true"/);
    assert.match(html, /Concern Resolution/);
    assert.match(html, /Mark Concern as Resolved/);
    assert.match(html, /bg-blue-600/);
    assert.match(html, /Cancel/);
    assert.match(html, /Mark as Resolved/);
  });

  it('renders red danger styling, disables controls while loading, and shows inline error + notes input', () => {
    const html = renderToStaticMarkup(
      React.createElement(ConfirmActionModal, {
        isOpen: true,
        variant: 'danger',
        eyebrow: 'Account Management',
        iconType: 'delete',
        title: 'Delete User Account',
        description: 'This action cannot be undone.',
        confirmLabel: 'Delete Account',
        loading: true,
        error: 'Cannot delete this account.',
        showInput: true,
        inputLabel: 'Reason (optional)',
        defaultInputValue: 'Duplicate account',
        onConfirm: () => {},
        onCancel: () => {},
      })
    );
    assert.match(html, /bg-red-600/);
    assert.match(html, /Processing\.\.\./);
    assert.match(html, /disabled=""/);
    assert.match(html, /Cannot delete this account\./);
    assert.match(html, /Reason \(optional\)/);
    assert.match(html, /Duplicate account/);
  });
});
