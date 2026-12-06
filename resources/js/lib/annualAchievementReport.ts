function csrfToken(): string {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

function xsrfTokenFromCookie(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    if (!match?.[1]) {
        return '';
    }

    try {
        return decodeURIComponent(match[1]);
    } catch {
        return match[1];
    }
}

function filenameFromDisposition(header: string | null): string | null {
    if (!header) {
        return null;
    }

    const utfMatch = header.match(/filename\*=UTF-8''([^;]+)/i);
    if (utfMatch?.[1]) {
        try {
            return decodeURIComponent(utfMatch[1]);
        } catch {
            return utfMatch[1];
        }
    }

    const plainMatch = header.match(/filename="?([^";]+)"?/i);

    return plainMatch?.[1] ?? null;
}

export async function downloadAnnualAchievementReport(url: string): Promise<void> {
    const token = csrfToken();
    const xsrf = xsrfTokenFromCookie();

    const response = await fetch(url, {
        method: 'GET',
        headers: {
            Accept: 'application/pdf',
            ...(token ? { 'X-CSRF-TOKEN': token } : {}),
            ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error('Failed to generate the annual achievement report.');
    }

    const blob = await response.blob();
    const objectUrl = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    const filename =
        filenameFromDisposition(response.headers.get('content-disposition')) ??
        'annual_achievement_report.pdf';

    anchor.href = objectUrl;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    URL.revokeObjectURL(objectUrl);
}

export async function postAnnualAchievementJson(
    url: string,
    body: Record<string, string | number> = {},
): Promise<boolean> {
    const token = csrfToken();
    const xsrf = xsrfTokenFromCookie();
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            ...(token ? { 'X-CSRF-TOKEN': token } : {}),
            ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify(token ? { ...body, _token: token } : body),
    });

    return response.ok;
}
