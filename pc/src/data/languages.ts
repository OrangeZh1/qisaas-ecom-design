import type { LanguageItem } from '@/types'

/** 多语言物料语言库 */
export const languages: LanguageItem[] = [
  { code: 'zh', native: '中文', zh: '中文', en: 'Chinese', flag: '🇨🇳', default: true },
  { code: 'zh-CN', native: '简体中文', zh: '简体中文', en: 'Simplified Chinese', flag: '🇨🇳' },
  { code: 'zh-TW', native: '繁體中文', zh: '繁体中文', en: 'Traditional Chinese', flag: '🇭🇰' },
  { code: 'en', native: 'English', zh: '英语', en: 'English', flag: '🇺🇸' },
  { code: 'ja', native: '日本語', zh: '日语', en: 'Japanese', flag: '🇯🇵' },
  { code: 'ko', native: '한국어', zh: '韩语', en: 'Korean', flag: '🇰🇷' },
  { code: 'th', native: 'ไทย', zh: '泰语', en: 'Thai', flag: '🇹🇭' },
  { code: 'vi', native: 'Tiếng Việt', zh: '越南语', en: 'Vietnamese', flag: '🇻🇳' },
  { code: 'id', native: 'Bahasa Indonesia', zh: '印尼语', en: 'Indonesian', flag: '🇮🇩' },
  { code: 'ms', native: 'Bahasa Melayu', zh: '马来语', en: 'Malay', flag: '🇲🇾' },
  { code: 'fil', native: 'Filipino', zh: '菲律宾语', en: 'Filipino', flag: '🇵🇭' },
  { code: 'ar', native: 'العربية', zh: '阿拉伯语', en: 'Arabic', flag: '🇸🇦', rtl: true },
  { code: 'he', native: 'עברית', zh: '希伯来语', en: 'Hebrew', flag: '🇮🇱', rtl: true },
  { code: 'hi', native: 'हिन्दी', zh: '印地语', en: 'Hindi', flag: '🇮🇳' },
  { code: 'es', native: 'Español', zh: '西班牙语', en: 'Spanish', flag: '🇪🇸' },
  { code: 'fr', native: 'Français', zh: '法语', en: 'French', flag: '🇫🇷' },
  { code: 'de', native: 'Deutsch', zh: '德语', en: 'German', flag: '🇩🇪' },
  { code: 'it', native: 'Italiano', zh: '意大利语', en: 'Italian', flag: '🇮🇹' },
  { code: 'pt', native: 'Português', zh: '葡萄牙语', en: 'Portuguese', flag: '🇵🇹' },
  { code: 'nl', native: 'Nederlands', zh: '荷兰语', en: 'Dutch', flag: '🇳🇱' },
  { code: 'pl', native: 'Polski', zh: '波兰语', en: 'Polish', flag: '🇵🇱' },
  { code: 'ru', native: 'Русский', zh: '俄语', en: 'Russian', flag: '🇷🇺' },
  { code: 'tr', native: 'Türkçe', zh: '土耳其语', en: 'Turkish', flag: '🇹🇷' },
  { code: 'uk', native: 'Українська', zh: '乌克兰语', en: 'Ukrainian', flag: '🇺🇦' },
  { code: 'cs', native: 'Čeština', zh: '捷克语', en: 'Czech', flag: '🇨🇿' },
  { code: 'sv', native: 'Svenska', zh: '瑞典语', en: 'Swedish', flag: '🇸🇪' },
  { code: 'da', native: 'Dansk', zh: '丹麦语', en: 'Danish', flag: '🇩🇰' },
  { code: 'fi', native: 'Suomi', zh: '芬兰语', en: 'Finnish', flag: '🇫🇮' },
  { code: 'nb', native: 'Norsk', zh: '挪威语', en: 'Norwegian', flag: '🇳🇴' },
  { code: 'el', native: 'Ελληνικά', zh: '希腊语', en: 'Greek', flag: '🇬🇷' },
  { code: 'ro', native: 'Română', zh: '罗马尼亚语', en: 'Romanian', flag: '🇷🇴' },
  { code: 'hu', native: 'Magyar', zh: '匈牙利语', en: 'Hungarian', flag: '🇭🇺' },
]

export const languageMap: Record<string, LanguageItem> = Object.fromEntries(
  languages.map((l) => [l.code, l]),
)
