export interface DownlineMember {
  id: string;
  name: string;
  rank: string;
  status: 'Active' | 'Inactive';
  sponsor: string;
  placementLeg?: 'Left Leg' | 'Right Leg';
  ppv: number;
  gpv: number;
  leftPv?: number;
  rightPv?: number;
  earnings: string;
  directCount: number;
  teamCount: number;
  joinDate: string;
  children?: DownlineMember[];
}

export interface AuthResponse {
  token: string;
  user: {
    id: string;
    name: string;
    norland_user_id: string;
    rank: string;
  };
}

