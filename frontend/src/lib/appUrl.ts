import { API_URL } from "@/lib/apiUrl";
import { useRegistrationInfo } from "@/lib/registration";

/** Address of the MCP server from the backend; derived from the API URL while loading or on failure. */
export function useMcpUrl(): string {
  const { data } = useRegistrationInfo();
  return data?.mcpUrl?.trim() || `${API_URL}/api/mcp`;
}
