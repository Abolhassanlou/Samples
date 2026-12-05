// A file's title for the workers' list: what the admin types, and until then the file's own name
// without its extension ("Anfahrtsplan.pdf" → "Anfahrtsplan").
export const titleFromFile = (file) => (file?.name || '').replace(/\.[^.]+$/, '')
