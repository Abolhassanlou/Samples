import client from '@/api/client'

// The company's own settings (one row per company). Event-related field here:
// team_chat_retention_days — null keeps team chats forever, 0 deletes them when
// the event ends, N deletes them N days after.
export const fetchCompanySettings = () => client.get('settings').then((r) => r.data.data)

export const updateCompanySettings = (payload) => client.put('settings', payload).then((r) => r.data.data)
