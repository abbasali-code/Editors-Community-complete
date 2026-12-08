'use strict';

const apiState = document.querySelector('#apiState');

async function checkApi() {
  if (!apiState) return;

  try {
    const response = await fetch('/api/v1/health', {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      cache: 'no-store'
    });

    if (!response.ok) {
      throw new Error('API health check failed');
    }

    const payload = await response.json();

    apiState.textContent = payload?.data?.status === 'ok'
      ? 'اتصال به API برقرار است'
      : 'وضعیت API نامشخص است';
  } catch {
    apiState.textContent = 'اتصال به API برقرار نشد';
  }
}

checkApi();
