import React from 'react'
import ReactDOM from 'react-dom/client'
import App from './App.jsx'
import { AuthProvider } from './context/AuthContext'
import { ErrorProvider } from './context/ErrorContext'
import './index.css'

document.addEventListener(
  'wheel',
  (event) => {
    if (event.target instanceof HTMLInputElement && event.target.type === 'number') {
      event.preventDefault()
    }
  },
  { passive: false }
)

ReactDOM.createRoot(document.getElementById('root')).render(
  <React.StrictMode>
    <AuthProvider>
      <ErrorProvider>
        <App />
      </ErrorProvider>
    </AuthProvider>
  </React.StrictMode>,
)
