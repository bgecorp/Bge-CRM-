import LoginCard from './LoginCard.jsx';
// Imported (not in /public) so the built file name changes whenever the picture changes,
// and browsers never keep showing an old copy.
import signinBg from './signin-bg.webp';
import './login.css';

/** The /login page: the city background and the sign-in card. */
export default function LoginPage({ onSignedIn }) {
  return (
    <div className="lg-page">
      <div className="lg-stage">
        <img className="lg-bg" src={signinBg} alt="" width="1671" height="941" decoding="async" fetchPriority="high" />
        <div className="lg-halo" aria-hidden="true" />
        <LoginCard onSignedIn={onSignedIn} />
      </div>
    </div>
  );
}
