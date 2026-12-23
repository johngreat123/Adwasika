/** Brand theme from the mockup: deep Ghana green primary, gold/amber accent. */
/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{js,jsx}'],
  darkMode: 'class',
  theme: {
    extend: {
      colors: {
        brand: {
          50: '#ecf7ef', 100: '#d2ecd9', 200: '#a6d9b4', 300: '#6fbf86', 400: '#3fa35e',
          500: '#228a46', DEFAULT: '#1B7A3A', 600: '#1B7A3A', 700: '#166331', 800: '#124f28', 900: '#0d3a1d',
        },
        accent: {
          50: '#fbf6e6', 100: '#f6eac2', 200: '#eed78a', 300: '#e4c253', DEFAULT: '#D4A72C', 400: '#D4A72C',
          500: '#bb8f1f', 600: '#97711a', 700: '#735617',
        },
        surface: '#f5f7f6',
      },
      fontFamily: {
        sans: ['Inter', 'Segoe UI', 'Roboto', 'Helvetica Neue', 'Arial', 'sans-serif'],
      },
      boxShadow: {
        card: '0 1px 2px rgba(16,24,40,.04), 0 4px 16px rgba(16,24,40,.06)',
      },
    },
  },
  plugins: [],
};
