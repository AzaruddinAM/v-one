import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { ApiService } from '../../core/api/api.service';
import { AuthStore } from '../../core/auth/auth.store';
import { errorMessage } from '../../core/utils/http-error';
import { FieldError } from '../../shared/field-error';
import { Icon } from '../../shared/icon';
import { AuthHero } from './auth-hero';

export const PHONE_PATTERN = /^\+?[0-9\s\-()]{10,20}$/;

type Mode = 'email' | 'phone';

@Component({
  selector: 'app-login',
  imports: [ReactiveFormsModule, RouterLink, Icon, FieldError, AuthHero],
  changeDetection: ChangeDetectionStrategy.OnPush,
  styleUrl: './auth.scss',
  template: `
    <app-auth-hero />
    <section class="panel">
      <div class="form">
        <div>
          <h1>Welcome back</h1>
          <p class="muted">
            @if (mode() === 'email') {
              Sign in with your email. We'll send you a one-time code.
            } @else {
              Sign in with your mobile number and password.
            }
          </p>
        </div>

        @if (emailAvailable()) {
          <div class="segmented" role="tablist" aria-label="Sign-in method">
            <button type="button" role="tab" id="mode-email" [class.is-active]="mode() === 'email'" [attr.aria-selected]="mode() === 'email'" (click)="setMode('email')">Email code</button>
            <button type="button" role="tab" id="mode-phone" [class.is-active]="mode() === 'phone'" [attr.aria-selected]="mode() === 'phone'" (click)="setMode('phone')">Mobile &amp; password</button>
          </div>
        }

        @if (expired()) {
          <div class="alert alert--warning"><app-icon name="alert" /> Your session expired. Please sign in again.</div>
        }
        @if (auth.error(); as error) {
          <div class="alert" role="alert"><app-icon name="alert" /> {{ error }}</div>
        }

        @if (mode() === 'email') {
          @if (!codeSent()) {
            <form class="form form--flat" [formGroup]="emailForm" (ngSubmit)="sendCode()" novalidate>
              <div class="field">
                <label for="email">Email</label>
                <div class="input-icon">
                  <app-icon name="mail" />
                  <input id="email" class="input" type="email" inputmode="email" autocomplete="email" formControlName="email" placeholder="you@business.com" />
                </div>
                <app-field-error [control]="emailForm.controls.email" label="Email" />
              </div>
              <button type="submit" class="btn btn--block btn--lg" [disabled]="sending()">
                @if (sending()) {
                  <span class="spinner"></span>
                }
                Send code
              </button>
            </form>
          } @else {
            <form class="form form--flat" [formGroup]="codeForm" (ngSubmit)="verify()" novalidate>
              <div class="alert alert--info" role="status"><app-icon name="mail" /> {{ notice() }}</div>
              <div class="field">
                <label for="code">6-digit code sent to {{ emailForm.controls.email.value }}</label>
                <div class="input-icon">
                  <app-icon name="lock" />
                  <input id="code" class="input code-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" formControlName="code" placeholder="123456" />
                </div>
                <app-field-error [control]="codeForm.controls.code" label="Code" />
              </div>
              <button type="submit" class="btn btn--block btn--lg" [disabled]="auth.loading()">
                @if (auth.loading()) {
                  <span class="spinner"></span>
                }
                Sign in
              </button>
              <p class="switch">
                <button type="button" class="link" (click)="sendCode()" [disabled]="sending()">Send a new code</button>
                ·
                <button type="button" class="link" (click)="changeEmail()">Use another email</button>
              </p>
            </form>
          }
          <p class="switch muted small">No email on your account yet? Use <button type="button" class="link" (click)="setMode('phone')">mobile &amp; password</button>, then add your email in Settings → Profile.</p>
        } @else {
          <form class="form form--flat" [formGroup]="form" (ngSubmit)="submit()" novalidate>
            <div class="field">
              <label for="phone">Mobile number</label>
              <div class="input-icon">
                <app-icon name="phone" />
                <input id="phone" class="input" type="tel" inputmode="tel" autocomplete="tel" formControlName="phone" placeholder="98765 43210" />
              </div>
              <app-field-error [control]="form.controls.phone" label="Mobile number" />
            </div>

            <div class="field">
              <label for="password">Password</label>
              <div class="input-icon">
                <app-icon name="lock" />
                <input id="password" class="input" [type]="showPassword() ? 'text' : 'password'" autocomplete="current-password" formControlName="password" placeholder="••••••••" />
                <button type="button" class="toggle" (click)="showPassword.set(!showPassword())">{{ showPassword() ? 'Hide' : 'Show' }}</button>
              </div>
              <app-field-error [control]="form.controls.password" label="Password" />
            </div>

            <button type="submit" class="btn btn--block btn--lg" [disabled]="auth.loading()">
              @if (auth.loading()) {
                <span class="spinner"></span>
              }
              Sign in
            </button>
          </form>
        }

        <p class="switch">New to v-one? <a routerLink="/register">Create a free account</a></p>
      </div>
    </section>
  `,
})
export class Login {
  protected readonly auth = inject(AuthStore);
  private readonly api = inject(ApiService);
  private readonly fb = inject(NonNullableFormBuilder);

  /** Bound from query params via withComponentInputBinding(). */
  readonly returnUrl = input<string>();
  readonly expired = input<string>();
  protected readonly showPassword = signal(false);

  /** Email sign-in shows only when the server can send mail; until then it's mobile + password. */
  protected readonly emailAvailable = signal(false);
  protected readonly mode = signal<Mode>('phone');
  protected readonly codeSent = signal(false);
  protected readonly sending = signal(false);
  protected readonly notice = signal('');

  protected readonly form = this.fb.group({
    phone: ['', [Validators.required, Validators.pattern(PHONE_PATTERN)]],
    password: ['', [Validators.required]],
  });

  protected readonly emailForm = this.fb.group({
    email: ['', [Validators.required, Validators.email]],
  });

  protected readonly codeForm = this.fb.group({
    code: ['', [Validators.required, Validators.pattern(/^\s*\d{6}\s*$/)]],
  });

  constructor() {
    this.auth.clearError();
    this.api.get<{ email_code: boolean }>('auth/login-options').subscribe({
      next: (o) => {
        this.emailAvailable.set(!!o?.email_code);
        if (o?.email_code) this.mode.set('email');
      },
      error: () => undefined,
    });
  }

  setMode(mode: Mode): void {
    this.auth.clearError();
    this.mode.set(mode);
  }

  submit(): void {
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }
    this.auth.login({ ...this.form.getRawValue(), returnUrl: this.returnUrl() });
  }

  sendCode(): void {
    if (this.emailForm.invalid) {
      this.emailForm.markAllAsTouched();
      return;
    }
    this.auth.clearError();
    this.sending.set(true);
    this.api.post<{ message: string }>('auth/email/code', { email: this.emailForm.getRawValue().email.trim() }).subscribe({
      next: (res) => {
        this.sending.set(false);
        this.notice.set(res.message);
        this.codeForm.reset();
        this.codeSent.set(true);
      },
      error: (err: unknown) => {
        this.sending.set(false);
        const tooMany = err instanceof HttpErrorResponse && err.status === 429;
        this.auth.setError(tooMany ? 'Please wait a minute before asking for another code.' : errorMessage(err, 'Could not send the code.'));
      },
    });
  }

  verify(): void {
    if (this.codeForm.invalid) {
      this.codeForm.markAllAsTouched();
      return;
    }
    this.auth.loginWithCode({
      email: this.emailForm.getRawValue().email.trim(),
      code: this.codeForm.getRawValue().code.trim(),
      returnUrl: this.returnUrl(),
    });
  }

  changeEmail(): void {
    this.auth.clearError();
    this.codeSent.set(false);
  }
}
