// Freigabe-Codes für AAOs, gleiches Muster wie layout-library.ts.
import { api, apiGet } from './api';
import { parseAao, type Aao } from './aao';

interface AaoResponse {
  code: string;
  name: string;
  mod_id: string | null;
  updated_at: string;
  aao: unknown;
}

function normalizeCode(code: string): string {
  return code.trim().toUpperCase();
}

export async function fetchSharedAao(code: string): Promise<{ aao: Aao; name: string; modId: string | null }> {
  const data = await apiGet<AaoResponse>('aao_get', { code: normalizeCode(code) });
  const aao = parseAao(data.aao);
  if (!aao) throw new Error('Die AAO vom Server ist ungültig.');
  return { aao, name: data.name, modId: data.mod_id ?? null };
}

// Mit Code wird die vorhandene Freigabe überschrieben, ohne Code entsteht eine neue.
export async function shareAao(aao: Aao, name: string, code?: string): Promise<string> {
  const payload: Record<string, unknown> = { name, aao };
  if (code) payload.code = normalizeCode(code);
  const data = await api<{ code?: string }>('aao_put', payload);
  const result = normalizeCode(String(data.code ?? code ?? ''));
  if (!result) throw new Error('Der Server hat keinen AAO-Code geliefert.');
  return result;
}
