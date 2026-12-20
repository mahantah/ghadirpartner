function gpLoginServiceError(message, status) {
    const busy = "سرور موقتاً شلوغ است. لطفاً چند دقیقه دیگر دوباره تلاش کنید.";
    const fallback = "ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.";
    const text = String(message || "").trim();
    if (status === 503 || status === 508) return busy;
    if (/doctype\s+html|<\s*\/?\s*[a-z][^>]*>|&lt;[a-z!]/i.test(text)) {
        return /\b(508|503)\b|insufficient resource|temporarily busy/i.test(text) ? busy : fallback;
    }
    return !text || text.length > 320 || /^(failed to fetch|networkerror|load failed)/i.test(text)
        ? fallback : text;
}
