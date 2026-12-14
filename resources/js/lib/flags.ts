const FLAGS: Record<string, string> = {
    en: 'gb',
    es: 'es',
    de: 'de',
    hi: 'in',
    ko: 'kr',
    'zh-CN': 'cn',
};

export function flagUrl(locale: string): string {
    return `https://flagcdn.com/${FLAGS[locale] ?? locale}.svg`;
}
