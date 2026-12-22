export interface User {
  id: number;
  name: string;
  username: string;
  email: string | null;
  phone: string;
  isAdmin: boolean;
  company: { id: number; name: string };
}

export interface AuthResponse {
  token: string;
  user: User;
}

export interface LoginRequest {
  // Username or email.
  login: string;
  password: string;
}

// The fields a user can change on their own profile.
export interface ProfileUpdate {
  name: string;
  username: string;
  email: string;
  phone: string;
  // Adding an email to an older account: the code emailed to it (requestEmailCode).
  emailCode?: string | null;
}

export interface PasswordChange {
  currentPassword: string;
  newPassword: string;
}

export interface SignupDetails {
  name: string;
  username: string;
  email: string;
  phone: string;
  company: string;
  password: string;
}

// Step 2 of sign-up: the same details plus the 6-digit code emailed in step 1.
export interface SignupRequest extends SignupDetails {
  code: string;
}
